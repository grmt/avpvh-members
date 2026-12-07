"""Tests for scripts/import-avpvh-camps.py.

Workbooks are generated per test with openpyxl; all names are fictitious.
No database is used: a fake cursor stands in for pymysql.
"""

import importlib.util
import json
import os
import sys
from datetime import date
from pathlib import Path

import openpyxl
import pytest

SCRIPTS = Path(__file__).resolve().parents[2] / 'scripts'
sys.path.insert(0, str(SCRIPTS))
_spec = importlib.util.spec_from_file_location(
    'import_avpvh_camps', SCRIPTS / 'import-avpvh-camps.py'
)
camps = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(camps)


# --- workbook builders -----------------------------------------------------

def legacy_workbook(path: Path, *, name_column=1, header_row=3, rows=(),
                    month_labels=None, days=(22, 23, 24, 25, 1, 2),
                    extra_headers=None, sheet_name='Inschrijving'):
    """Older registration form: name header, day numbers, months 2 rows up.

    rows: dicts keyed 'name', 'd<n>' (n-th day column) or 'x<n>' (n-th column
    after the day grid). extra_headers: {n: (row offset, label)} for the
    columns after the day grid.
    """
    workbook = openpyxl.Workbook()
    sheet = workbook.active
    sheet.title = sheet_name
    first_day = name_column + 1
    after = first_day + len(days)
    sheet.cell(row=header_row, column=name_column, value='VOORNAAM & ACHTERNAAM')
    for offset, day in enumerate(days):
        sheet.cell(row=header_row, column=first_day + offset, value=day)
    # Like the real files: the first heading sits one column after the first day.
    labels = month_labels if month_labels is not None else {1: 'Juli'}
    for offset, label in labels.items():
        sheet.cell(row=header_row - 2, column=first_day + offset, value=label)
    for offset, (row_delta, label) in (extra_headers or {}).items():
        sheet.cell(row=header_row + row_delta, column=after + offset, value=label)
    for index, values in enumerate(rows, start=1):
        for key, value in values.items():
            if key == 'name':
                column = name_column
            elif key.startswith('d'):
                column = first_day + int(key[1:])
            else:
                column = after + int(key[1:])
            sheet.cell(row=header_row + index, column=column, value=value)
    workbook.save(path)
    return path


def modern_workbook(path: Path, rows=()):
    """The fixed 'totaal inschrijvingen' grid of 2019 and later."""
    workbook = openpyxl.Workbook()
    sheet = workbook.active
    sheet.title = 'totaal inschrijvingen'
    sheet.cell(row=camps.MONTH_ROW, column=camps.FIRST_DAY_COLUMN, value='juli')
    sheet.cell(row=camps.DAY_ROW, column=camps.FIRST_DAY_COLUMN, value=30)
    sheet.cell(row=camps.DAY_ROW, column=camps.FIRST_DAY_COLUMN + 1, value=31)
    sheet.cell(row=camps.MONTH_ROW, column=camps.FIRST_DAY_COLUMN + 2, value='augustus')
    sheet.cell(row=camps.DAY_ROW, column=camps.FIRST_DAY_COLUMN + 2, value=1)
    for index, (name, statuses) in enumerate(rows):
        row = camps.FIRST_PARTICIPANT_ROW + index
        sheet.cell(row=row, column=camps.NAME_COLUMN, value=name)
        for offset, status in enumerate(statuses):
            sheet.cell(row=row, column=camps.FIRST_DAY_COLUMN + offset, value=status)
    workbook.save(path)
    return path


def open_sheet(path: Path):
    return camps.open_workbook(path)


# --- fakes -----------------------------------------------------------------

class FakeCursor:
    """Answers the importer's queries from in-memory rows.

    activities: (id, name, year, type_id) tuples.
    """

    def __init__(self, members=(), aliases=(), activities=(), kamp_type=7):
        self.members = list(members)
        self.aliases = list(aliases)
        self.activities = list(activities)
        self.kamp_type = kamp_type
        self.executed = []
        self._result = []
        self.lastrowid = 100

    def execute(self, sql, params=()):
        sql = ' '.join(sql.split())
        self.executed.append((sql, params))
        self._result = []
        if 'FROM pvh_avm_members' in sql:
            self._result = self.members
        elif 'FROM pvh_avm_member_name_aliases' in sql:
            self._result = self.aliases
        elif 'FROM pvh_avm_activity_types' in sql:
            self._result = [(self.kamp_type,)] if self.kamp_type else []
        elif 'FROM pvh_avm_activities WHERE type_id' in sql:
            type_id, year = params
            self._result = [(a, n) for a, n, y, t in self.activities if t == type_id and y == year]
        elif 'FROM pvh_avm_activities WHERE name' in sql:
            name, year = params
            self._result = [(a,) for a, n, y, _ in self.activities if n == name and y == year]
        elif sql.startswith('INSERT'):
            self.lastrowid += 1

    def fetchall(self):
        return self._result

    def fetchone(self):
        return self._result[0] if self._result else None

    def inserts(self, table):
        return [(sql, params) for sql, params in self.executed
                if sql.startswith(f'INSERT INTO {table} ')]


class FakeXlrdSheet:
    """Just the parts of xlrd's Sheet the importer uses (0-based cells)."""

    def __init__(self, name, cells):
        self.name = name
        self.cells = cells
        self.nrows = max((r for r, _ in cells), default=-1) + 1
        self.ncols = max((c for _, c in cells), default=-1) + 1

    def cell_value(self, row, column):
        return self.cells.get((row, column), '')


class FakeXlrdBook:
    def __init__(self, *sheets):
        self.sheets = sheets
        self.nsheets = len(sheets)

    def sheet_by_index(self, index):
        return self.sheets[index]


# --- workbook selection ----------------------------------------------------

def touch(path: Path):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(b'')
    return path


def test_workbook_paths_prefers_overview_and_falls_back_per_camp(tmp_path):
    overview = touch(tmp_path / '2016 Plaats' / 'Overzicht Inschrijvingen 2016.xlsx')
    touch(tmp_path / '2016 Plaats' / 'inschrijvingen tussenstand.xlsx')
    general = touch(tmp_path / '2011 Plaats' / 'Inschrijvingsformulier Plaats algemeen.xlsx')
    touch(tmp_path / '2011 Plaats' / 'inschrijvingsformulier 2011 voorbeeld persoon.xlsx')
    collected = touch(tmp_path / '2013 Plaats' / 'Inschrijvingen Plaats 2013.xls')
    touch(tmp_path / '2013 Plaats' / 'Inschrijvingsformulier Plaats2013.xls')
    touch(tmp_path / '2014 Plaats' / 'sub' / 'Inschrijvingen in submap.xlsx')
    touch(tmp_path / '2015 Plaats' / '~$Inschrijvingen lock.xlsx')
    touch(tmp_path / 'Inschrijvingen in de root.xlsx')
    touch(tmp_path / '2012 Plaats' / 'notes.txt')

    assert camps.workbook_paths(tmp_path, latest=False) == sorted(
        [overview, general, collected]
    )


def test_workbook_paths_latest_only_uses_overviews(tmp_path):
    touch(tmp_path / '2011 Plaats' / 'Inschrijvingen algemeen.xlsx')
    with pytest.raises(SystemExit):
        camps.workbook_paths(tmp_path, latest=True)
    newest = touch(tmp_path / '2025 Plaats' / 'Overzicht 2025.xlsx')
    assert camps.workbook_paths(tmp_path, latest=True) == [newest]


def test_workbook_paths_single_file_and_errors(tmp_path):
    single = touch(tmp_path / 'any.xlsx')
    assert camps.workbook_paths(single, latest=False) == [single]
    with pytest.raises(SystemExit):
        camps.workbook_paths(touch(tmp_path / 'any.csv'), latest=False)
    with pytest.raises(SystemExit):
        camps.workbook_paths(tmp_path / 'missing', latest=False)
    empty = tmp_path / 'empty'
    empty.mkdir()
    with pytest.raises(SystemExit):
        camps.workbook_paths(empty, latest=False)


# --- legacy layout ---------------------------------------------------------

def test_legacy_sheet_found_in_column_b(tmp_path):
    path = legacy_workbook(tmp_path / 'b.xlsx', name_column=2, header_row=3)
    workbook, kind = open_sheet(path)
    sheet, header_row, name_column = camps.get_legacy_sheet(workbook, kind)
    assert (header_row, name_column) == (3, 2)
    assert sheet.title == 'Inschrijving'


def test_legacy_sheet_missing_or_without_header(tmp_path):
    workbook, kind = open_sheet(legacy_workbook(tmp_path / 'x.xlsx', sheet_name='Blad1'))
    assert camps.get_legacy_sheet(workbook, kind) is None

    workbook = openpyxl.Workbook()
    workbook.active.title = 'Inschrijving'
    workbook.active['A1'] = 'Iets anders'
    assert camps.get_legacy_sheet(workbook, 'openpyxl') is None


def test_legacy_sheet_with_xlrd_book():
    sheet = FakeXlrdSheet('Inschrijving ', {(2, 1): 'VOORNAAM & ACHTERNAAM hieronder', (2, 2): 19.0})
    book = FakeXlrdBook(FakeXlrdSheet('Informatie', {(0, 0): 'x'}), sheet)
    found, header_row, name_column = camps.get_legacy_sheet(book, 'xlrd')
    assert found is sheet
    assert (header_row, name_column) == (3, 2)
    assert camps.sheet_size(sheet, 'xlrd') == (3, 3)
    assert camps.get_legacy_sheet(FakeXlrdBook(FakeXlrdSheet('Blad1', {})), 'xlrd') is None


def test_legacy_dates_roll_over_on_day_number_not_heading(tmp_path):
    # "Augustus" placed over 24 July must not move 24/25 July into August.
    path = legacy_workbook(tmp_path / 'd.xlsx', month_labels={1: 'Juli', 2: 'Augustus'})
    workbook, kind = open_sheet(path)
    sheet, header_row, name_column = camps.get_legacy_sheet(workbook, kind)
    dates = camps.legacy_date_columns(sheet, kind, header_row, name_column, 2011)
    assert list(dates.values()) == [
        date(2011, 7, 22), date(2011, 7, 23), date(2011, 7, 24),
        date(2011, 7, 25), date(2011, 8, 1), date(2011, 8, 2),
    ]


def test_modern_dates_ignore_a_misplaced_month_heading(tmp_path):
    # As in 2021: "Augustus" over 31 July must not make it 31 August.
    path = modern_workbook(tmp_path / 'm.xlsx')
    workbook, kind = open_sheet(path)
    sheet = workbook['totaal inschrijvingen']
    first = camps.FIRST_DAY_COLUMN
    sheet.cell(row=camps.MONTH_ROW, column=first + 2, value=None)
    sheet.cell(row=camps.MONTH_ROW, column=first + 1, value='augustus')
    assert list(camps.camp_date_columns(sheet, kind, 2021).values()) == [
        date(2021, 7, 30), date(2021, 7, 31), date(2021, 8, 1),
    ]


def test_day_number_outside_the_month_is_rejected():
    with pytest.raises(ValueError, match='invalid camp day 32'):
        camps.dates_from_day_numbers([(5, 30), (6, 32)], 7, 2021)


def test_legacy_dates_roll_over_into_next_year(tmp_path):
    path = legacy_workbook(tmp_path / 'y.xlsx', days=(30, 31, 1), month_labels={0: 'December'})
    workbook, kind = open_sheet(path)
    sheet, header_row, name_column = camps.get_legacy_sheet(workbook, kind)
    dates = camps.legacy_date_columns(sheet, kind, header_row, name_column, 2011)
    assert list(dates.values())[-1] == date(2012, 1, 1)


@pytest.mark.parametrize('kwargs, message', [
    ({'days': ()}, 'no day numbers'),
    ({'month_labels': {}}, 'no month headings'),
    ({'month_labels': {0: 'Julember'}}, 'unknown month heading'),
])
def test_legacy_dates_errors(tmp_path, kwargs, message):
    workbook, kind = open_sheet(legacy_workbook(tmp_path / 'e.xlsx', **kwargs))
    sheet, header_row, name_column = camps.get_legacy_sheet(workbook, kind)
    with pytest.raises(ValueError, match=message):
        camps.legacy_date_columns(sheet, kind, header_row, name_column, 2011)


def legacy_rows(tmp_path, rows, extra_headers):
    path = legacy_workbook(tmp_path / 'p.xlsx', rows=rows, extra_headers=extra_headers)
    workbook, kind = open_sheet(path)
    sheet, header_row, name_column = camps.get_legacy_sheet(workbook, kind)
    dates = camps.legacy_date_columns(sheet, kind, header_row, name_column, 2011)
    return list(camps.legacy_participant_rows(sheet, kind, header_row, name_column, dates))


def test_legacy_participants_read_nights_notes_and_diet(tmp_path):
    headers = {0: (0, 'NACHTEN'), 1: (-1, 'Opmerkingen:'), 2: (-2, 'Eetopmerkingen')}
    rows = [
        {'name': 'Anna Voorbeeld', 'd0': 'v', 'd1': 'v', 'x0': 2, 'x1': 'Komt later', 'x2': 'vegetarisch'},
        {'name': 'Bram Testpersoon', 'd2': 'k', 'd3': 'k', 'd4': 'on', 'x1': 12.5},
        {'name': 'Volwassenen', 'd0': 17, 'd1': 18},
        {'name': 'Totaal per dag', 'd0': 'x'},
        {'name': 'Cor Leeg'},
        {'name': 'Dien Alleennotitie', 'x1': 'misschien'},
    ]
    people = legacy_rows(tmp_path, rows, headers)

    assert [person['name'] for person in people] == [
        'Anna Voorbeeld', 'Bram Testpersoon', 'Dien Alleennotitie',
    ]
    anna, bram, dien = people
    assert anna['nights'] == 2
    assert anna['notes'] == 'Komt later'
    assert anna['diet'] == 'vegetarisch'
    assert anna['days'][date(2011, 7, 22)] == 'v'
    assert anna['nawacht'] == 0
    # No nights value: counted from the grid, "on" (daytime only) excluded.
    assert bram['nights'] == 2
    assert bram['notes'] is None  # numeric note cells are calculations, not notes
    assert bram['diet'] is None
    assert dien['nights'] == 0


def test_legacy_participants_without_label_columns(tmp_path):
    people = legacy_rows(tmp_path, [{'name': 'Eva Fictief', 'd0': 'n', 'd1': 'n?'}], {})
    assert people[0]['nights'] == 1  # an uncertain "n?" is not counted


# --- layout detection and import -------------------------------------------

def test_read_participants_uses_modern_sheet_when_present(tmp_path):
    path = modern_workbook(tmp_path / 'm.xlsx', [('Fien Fictief', ['n', 'n', 'on'])])
    workbook, kind = open_sheet(path)
    dates, participants = camps.read_participants(workbook, kind, 2025)
    assert min(dates.values()) == date(2025, 7, 30)
    assert [person['name'] for person in participants] == ['Fien Fictief']


def test_read_participants_uses_legacy_sheet_and_reports_neither(tmp_path):
    path = legacy_workbook(tmp_path / 'l.xlsx', rows=[{'name': 'Gijs Fictief', 'd0': 'v'}])
    workbook, kind = open_sheet(path)
    dates, participants = camps.read_participants(workbook, kind, 2011)
    assert min(dates.values()) == date(2011, 7, 22)
    assert [person['name'] for person in participants] == ['Gijs Fictief']

    other = openpyxl.Workbook()
    other.active.title = 'Blad1'
    with pytest.raises(ValueError, match='neither sheet'):
        camps.read_participants(other, 'openpyxl', 2011)


def test_read_participants_reads_2015_2018_overview_in_older_shape(tmp_path):
    """'totaal inschrijvingen' with the name header in column C, rows 3 and 5."""
    rows = [
        {'name': 'Totaal', 'd0': 14, 'd1': 11},
        {'name': 'Volwassenen', 'd0': 12, 'd1': 9},
        {'name': 'VOORNAAM & ACHTERNAAM hieronder'},
        {'name': 'Hanna Fictief', 'd0': 'n', 'd1': 'n', 'd2': 'on', 'x0': 2, 'x1': 'x', 'x2': 'Komt laat'},
        {'name': 'Ids Voorbeeld', 'd3': 'n'},
    ]
    path = legacy_workbook(
        tmp_path / 'o.xlsx', name_column=3, header_row=5, rows=rows,
        sheet_name='totaal inschrijvingen', month_labels={0: 'Juli'},
        days=(25, 26, 27, 28), extra_headers={0: (-1, 'Aantal Nachten'), 1: (-1, 'Nawacht'), 2: (-1, 'Opmerkingen:')},
    )
    workbook, kind = open_sheet(path)
    dates, participants = camps.read_participants(workbook, kind, 2015)
    people = list(participants)

    assert min(dates.values()) == date(2015, 7, 25)
    assert [person['name'] for person in people] == ['Hanna Fictief', 'Ids Voorbeeld']
    assert people[0]['nights'] == 2
    assert people[0]['nawacht'] == 1
    assert people[0]['notes'] == 'Komt laat'
    assert people[1]['nawacht'] == 0


def test_read_participants_keeps_fixed_grid_when_header_is_in_column_d(tmp_path):
    path = modern_workbook(tmp_path / 'm.xlsx', [('Fien Fictief', ['n', 'n', 'on'])])
    workbook, kind = open_sheet(path)
    workbook.active.cell(row=camps.DAY_ROW, column=camps.NAME_COLUMN, value='VOORNAAM & ACHTERNAAM hieronder')
    _, participants = camps.read_participants(workbook, kind, 2025)
    assert [person['name'] for person in participants] == ['Fien Fictief']


def test_workbook_paths_reads_one_of_a_workbook_and_its_exported_copy(tmp_path):
    folder = tmp_path / '2014 Plaats'
    older = touch(folder / 'Inschrijvingen Overzicht 2014.xlsx')
    newer = touch(folder / 'Inschrijvingen Overzicht 2014.xlsx.xlsx')
    other = touch(folder / 'Inschrijvingen Overzicht 2014 voor gemeente.xlsx')
    os.utime(older, (1_000_000, 1_000_000))
    os.utime(newer, (2_000_000, 2_000_000))
    assert camps.workbook_paths(tmp_path, latest=False) == sorted([newer, other])
    os.utime(older, (3_000_000, 3_000_000))
    assert camps.workbook_paths(tmp_path, latest=False) == sorted([older, other])


def camp_dir_workbook(tmp_path):
    folder = tmp_path / '2011 Plaats'
    folder.mkdir()
    rows = [
        {'name': 'Anna Voorbeeld', 'd0': 'v', 'd1': 'v'},
        {'name': 'Onbekend Persoon', 'd0': 'v'},
    ]
    return legacy_workbook(folder / 'Inschrijvingen algemeen.xlsx', rows=rows)


def test_import_file_dry_run_counts_without_writing(tmp_path, capsys):
    path = camp_dir_workbook(tmp_path)
    cursor = FakeCursor(members=[(1, 'Anna', None, 'Voorbeeld')])
    matcher = camps.MemberMatcher(cursor)
    result = camps.import_file(cursor, matcher, path, kamp_type_id=7, dry_run=True)
    assert result == (1, 1, 0)
    assert not any(sql.startswith('INSERT') for sql, _ in cursor.executed)
    output = capsys.readouterr().out
    assert "activity='Plaats'" in output
    assert 'UNMATCHED: Onbekend Persoon' in output


def test_import_file_writes_participation_and_days(tmp_path):
    path = camp_dir_workbook(tmp_path)
    cursor = FakeCursor(members=[(1, 'Anna', None, 'Voorbeeld')])
    matcher = camps.MemberMatcher(cursor)
    result = camps.import_file(cursor, matcher, path, kamp_type_id=7, dry_run=False)
    assert result == (1, 1, 0)
    (_, params), = cursor.inserts('pvh_avm_activities')
    assert params == ('Plaats', 7, 2011, 'Plaats', '2011-07-22', '2011-08-02')
    assert len(cursor.inserts('pvh_avm_activity_participation_days')) == 2


def test_import_file_skips_unreadable_layout(tmp_path, capsys):
    folder = tmp_path / '2011 Plaats'
    folder.mkdir()
    other = openpyxl.Workbook()
    other.active.title = 'Blad1'
    other.save(folder / 'Inschrijvingen.xlsx')
    cursor = FakeCursor()
    result = camps.import_file(cursor, camps.MemberMatcher(cursor),
                               folder / 'Inschrijvingen.xlsx', 7, True)
    assert result == (0, 0, 0)
    assert 'SKIP (neither sheet' in capsys.readouterr().out


# --- camp activity and name variants ---------------------------------------

@pytest.mark.parametrize('folder, expected', [
    ('2021 Plaats III', (2021, 'Plaats', 'Plaats III')),
    ('2019 Plaats ', (2019, 'Plaats', 'Plaats')),
    ('2011 Twee Woorden', (2011, 'Twee Woorden', 'Twee Woorden')),
    ('Zonder jaar', (None, 'Zonder jaar', 'Zonder jaar')),
    ('2015 II', (2015, 'II', 'II')),
])
def test_extract_year_activity_names_camp_after_place(tmp_path, folder, expected):
    assert camps.extract_year_activity(tmp_path / folder / 'x.xlsx') == expected


def test_matcher_uses_recorded_name_variants():
    cursor = FakeCursor(
        members=[(1, 'Anna', None, 'Voorbeeld'), (2, 'Bram', 'de', 'Testpersoon')],
        aliases=[(1, 'Annie', '', 'Voorbeeld'), (2, 'Anna', '', 'Voorbeeld')],
    )
    matcher = camps.MemberMatcher(cursor)
    assert matcher.find('Annie Voorbeeld') == (1, 'matched')
    assert matcher.find('Bram de Testpersoon') == (2, 'matched')
    # A variant equal to another member's name makes it ambiguous.
    assert matcher.find('Anna Voorbeeld') == (None, 'ambiguous')
    assert matcher.find('Cor Onbekend') == (None, 'unmatched')


DATES = [date(2021, 7, 24), date(2021, 8, 7)]


def test_activity_reuses_the_years_only_camp_whatever_its_name(capsys):
    cursor = FakeCursor(activities=[(11, 'Plaats', 2021, 7), (40, 'Lezing', 2021, 3)])
    result = camps.get_or_create_activity(cursor, 'Plaats', 2021, 'Plaats III', 7, DATES, False)
    assert result == (11, True)
    cursor = FakeCursor(activities=[(11, 'Andere naam', 2021, 7)])
    assert camps.get_or_create_activity(cursor, 'Plaats', 2021, 'Plaats III', 7, DATES, False) == (11, True)
    assert not cursor.inserts('pvh_avm_activities')
    assert "using Kamp activity id=11 'Andere naam'" in capsys.readouterr().out


def test_activity_with_several_camps_needs_a_unique_name(capsys):
    cursor = FakeCursor(activities=[(11, 'Plaats', 2021, 7), (12, 'Elders', 2021, 7)])
    assert camps.get_or_create_activity(cursor, 'plaats', 2021, 'Plaats', 7, DATES, False) == (11, True)
    assert camps.get_or_create_activity(cursor, 'Derde', 2021, 'Derde', 7, DATES, False) == (None, False)
    assert 'SKIP: several Kamp activities in 2021' in capsys.readouterr().out


def test_activity_refuses_name_taken_by_other_type(capsys):
    cursor = FakeCursor(activities=[(40, 'Plaats', 2021, 3)])
    assert camps.get_or_create_activity(cursor, 'Plaats', 2021, 'Plaats', 7, DATES, False) == (None, False)
    assert 'non-Kamp activity' in capsys.readouterr().out
    assert not cursor.inserts('pvh_avm_activities')


def test_activity_created_with_dates_or_announced_in_dry_run(capsys):
    cursor = FakeCursor()
    assert camps.get_or_create_activity(cursor, 'Plaats', 2021, 'Plaats III', 7, DATES, True) == (None, True)
    assert not cursor.inserts('pvh_avm_activities')
    assert "would create Kamp activity: Plaats (2021), kenmerk 'Plaats III'" in capsys.readouterr().out
    activity_id, usable = camps.get_or_create_activity(cursor, 'Plaats', 2021, 'Plaats III', 7, DATES, False)
    assert usable
    assert activity_id == cursor.lastrowid
    (_, params), = cursor.inserts('pvh_avm_activities')
    assert params == ('Plaats', 7, 2021, 'Plaats III', '2021-07-24', '2021-08-07')


def test_import_file_skips_workbook_when_camp_is_ambiguous(tmp_path):
    path = camp_dir_workbook(tmp_path)
    cursor = FakeCursor(
        members=[(1, 'Anna', None, 'Voorbeeld')],
        activities=[(11, 'Een', 2011, 7), (12, 'Twee', 2011, 7)],
    )
    result = camps.import_file(cursor, camps.MemberMatcher(cursor), path, 7, False)
    assert result == (0, 0, 0)
    assert not cursor.inserts('pvh_avm_activity_participation')


# --- unmatched people for create-camp-visitors.php --------------------------

@pytest.mark.parametrize('name, expected', [
    ('Fictief van den Proef', ('Fictief', 'van den', 'Proef', False)),
    ('Anna de Proef', ('Anna', 'de', 'Proef', False)),
    ('Proef, Fictief van den', ('Fictief', 'van den', 'Proef', False)),
    ('Voorbeeld, Anna', ('Anna', '', 'Voorbeeld', False)),
    ('Piet  Voorbeeld', ('Piet', '', 'Voorbeeld', False)),
    ('Anna Maria Voorbeeld', ('Anna', '', 'Maria Voorbeeld', True)),
    ('Fictief v.d. Proef', ('Fictief', '', 'v.d. Proef', True)),
    ('Eenwoord', ('Eenwoord', '', '', True)),
    ('Fictief van der Voorbeeld', ('Fictief', 'van der', 'Voorbeeld', False)),
])
def test_split_full_name(name, expected):
    keys = ('first_name', 'suffix', 'last_name', 'review')
    assert camps.split_full_name(name) == dict(zip(keys, expected))


@pytest.mark.parametrize('sheet_name, expected', [
    ('Fictief Proef (aspirant)', 'Fictief Proef'),
    ('Fictief\xa0 Proef', 'Fictief Proef'),
    ('Fictief (Fie) Proef', 'Fictief (Fie) Proef'),
    ('Fictief Proef', 'Fictief Proef'),
])
def test_person_name_drops_a_trailing_note(sheet_name, expected):
    assert camps.person_name(sheet_name) == expected


def test_matcher_matches_last_name_first_with_trailing_tussenvoegsel():
    cursor = FakeCursor(members=[(4, 'Fictief', 'van den', 'Voorbeeld')])
    matcher = camps.MemberMatcher(cursor)
    assert matcher.find('Voorbeeld, Fictief van den') == (4, 'matched')


def test_import_file_collects_unmatched_people_once(tmp_path):
    path = camp_dir_workbook(tmp_path)
    cursor = FakeCursor(members=[(1, 'Anna', None, 'Voorbeeld')])
    matcher = camps.MemberMatcher(cursor)
    unknown = {}
    camps.import_file(cursor, matcher, path, kamp_type_id=7, dry_run=True, unknown=unknown)
    camps.import_file(cursor, matcher, path, kamp_type_id=7, dry_run=True, unknown=unknown)
    assert unknown == {'onbekend persoon': {'name': 'Onbekend Persoon', 'camps': {'2011 Plaats'}}}


def test_write_unmatched_proposes_split_and_lists_camps(tmp_path, capsys):
    out = tmp_path / 'camp-unmatched.local.json'
    camps.write_unmatched(out, {
        'zeta persoon': {'name': 'Zeta Persoon', 'camps': {'2013 B', '2012 A'}},
        'anna de proef': {'name': 'Anna de Proef', 'camps': {'2011 C'}},
    })
    data = json.loads(out.read_text(encoding='utf-8'))
    assert data['status'] == 'visitor'
    assert [p['name'] for p in data['people']] == ['Anna de Proef', 'Zeta Persoon']
    assert data['people'][0] == {
        'name': 'Anna de Proef', 'first_name': 'Anna', 'suffix': 'de',
        'last_name': 'Proef', 'review': False, 'camps': ['2011 C'], 'create': True,
    }
    assert data['people'][1]['camps'] == ['2012 A', '2013 B']
    assert 'Wrote 2 unmatched people' in capsys.readouterr().out


@pytest.mark.parametrize('name', ['names.json', '../x.local.json', '/tmp/x.local.json', 'sub/x.local.json'])
def test_main_refuses_unmatched_out_other_than_a_local_file_name(tmp_path, monkeypatch, name):
    monkeypatch.setattr(sys, 'argv', ['import-avpvh-camps.py', str(tmp_path), '--unmatched-out', name])
    with pytest.raises(SystemExit, match='file name'):
        camps.main()


def test_unmatched_path_is_next_to_the_script():
    assert camps.unmatched_path('camp-unmatched.local.json') == camps.UNMATCHED_DIR / 'camp-unmatched.local.json'


def test_main_dry_run_writes_unmatched_file(tmp_path, monkeypatch):
    path = camp_dir_workbook(tmp_path)
    cursor = FakeCursor(members=[(1, 'Anna', None, 'Voorbeeld')], activities=[(5, 'Plaats', 2011, 7)])

    class Connection:
        def cursor(self):
            class Context:
                def __enter__(self_inner):
                    return cursor
                def __exit__(self_inner, *exc):
                    return False
            return Context()
        rolled_back = closed = False
        def rollback(self):
            Connection.rolled_back = True
        def commit(self):
            raise AssertionError('dry-run must not commit')
        def close(self):
            Connection.closed = True

    monkeypatch.setattr(camps, 'UNMATCHED_DIR', tmp_path)
    monkeypatch.setattr(camps, 'read_secret', lambda _: 'x')
    monkeypatch.setattr(camps, 'get_db', lambda _: Connection())
    monkeypatch.setattr(sys, 'argv', ['import-avpvh-camps.py', str(path.parent.parent),
                                      '--dry-run', '--unmatched-out', 'camp.local.json'])
    with pytest.raises(SystemExit) as exit_info:
        camps.main()
    assert exit_info.value.code == 2
    assert Connection.rolled_back and Connection.closed
    data = json.loads((tmp_path / 'camp.local.json').read_text(encoding='utf-8'))
    assert [p['name'] for p in data['people']] == ['Onbekend Persoon']


# --- volunteer register (2010) ---------------------------------------------

def register_workbook(path: Path, rows, header_row=1):
    """The register for the authorities: names, ID numbers, dates; fictitious."""
    workbook = openpyxl.Workbook()
    sheet = workbook.active
    sheet.title = 'gegevens vrijwilligers'
    headers = ['Naam\xa0(Verplicht)', 'Voornamen', 'Voornaam', 'Rijksregisternummer/BSN/ ',
               'Nummer identiteitskaart:\xa0', 'Geboortedatum:\xa0(Verplicht',
               'Begindatum:\xa0(Verplicht)', 'Einddatum\xa0(Verplicht)', 'adres', 'Geboorteplaats:\xa0(Verplich']
    for column, label in enumerate(headers, start=1):
        sheet.cell(row=header_row, column=column, value=label)
    for index, values in enumerate(rows, start=header_row + 1):
        for column, value in enumerate(values, start=1):
            sheet.cell(row=index, column=column, value=value)
    workbook.create_sheet('Sheet2')
    workbook.save(path)
    return path


def test_register_reads_names_and_days_only(tmp_path):
    from datetime import datetime
    path = register_workbook(tmp_path / 'r.xlsx', [
        ['Fictief', 'Joris Pieter', 'Joop', '999999990', 'XX1234567', datetime(1970, 1, 2),
         datetime(2010, 7, 10), datetime(2010, 7, 13), 'Proeflaan 1, 1234 AB Teststad', 'Teststad'],
        ['van Voorbeeld', 'Karel', 'Karel', '999999991', 'YY7654321', datetime(1980, 3, 4),
         '12-07-2010', '12-07-2010'],
        ['Leeg', 'Leeg', 'Leeg', '999999992', 'ZZ1', None, None, None],
        [None, None, None, None, None, None, None, None],
    ])
    workbook, kind = open_sheet(path)
    dates, people = camps.read_participants(workbook, kind, 2010)
    assert [p['name'] for p in people] == ['Joop Fictief', 'Karel van Voorbeeld']
    assert people[0]['days'] == {date(2010, 7, 10): 'n', date(2010, 7, 11): 'n',
                                 date(2010, 7, 12): 'n', date(2010, 7, 13): 'on'}
    assert people[0]['nights'] == 3
    assert people[1]['days'] == {date(2010, 7, 12): 'on'}
    assert people[1]['nights'] == 0
    assert min(dates.values()) == date(2010, 7, 10)
    assert max(dates.values()) == date(2010, 7, 13)
    assert people[0]['details'] == {'address': 'Proeflaan 1, 1234 AB Teststad', 'birth_date': '1970-01-02',
                                    'birth_place': 'Teststad', 'passport_name': 'Joris Pieter'}
    assert people[1]['details'] == {'address': '', 'birth_date': '1980-03-04', 'birth_place': '',
                                    'passport_name': 'Karel'}
    # Nothing from the ID or identity card columns comes along.
    flat = repr((dates, people))
    for secret in ('999999990', 'XX1234567'):
        assert secret not in flat


def test_register_without_detail_columns_has_no_details(tmp_path):
    from datetime import datetime
    workbook = openpyxl.Workbook()
    sheet = workbook.active
    for column, label in enumerate(['Naam', 'Voornaam', 'Begindatum', 'Einddatum'], start=1):
        sheet.cell(row=1, column=column, value=label)
    for column, value in enumerate(['Fictief', 'Joop', datetime(2010, 7, 10), datetime(2010, 7, 11)], start=1):
        sheet.cell(row=2, column=column, value=value)
    workbook.save(tmp_path / 'n.xlsx')
    _, people = camps.read_participants(*open_sheet(tmp_path / 'n.xlsx'), 2010)
    assert 'details' not in people[0]


def test_register_surname_with_prefix_after_a_comma(tmp_path):
    from datetime import datetime
    assert camps.register_surname('Voorbeeld, van der') == 'van der Voorbeeld'
    assert camps.register_surname('Fictief') == 'Fictief'
    path = register_workbook(tmp_path / 's.xlsx', [
        ['Proef, ter', 'Anna', 'Anna', '', '', None, datetime(2010, 7, 10), datetime(2010, 7, 11)],
    ])
    _, people = camps.read_participants(*open_sheet(path), 2010)
    assert people[0]['name'] == 'Anna ter Proef'


def test_register_passport_name_and_given_name_fallback(tmp_path, capsys):
    from datetime import datetime
    path = register_workbook(tmp_path / 'g.xlsx', [
        # The usual way: official names in "Voornamen", the known name in "Voornaam".
        ['Proef', 'Johanna Maria', 'Anna', '', '', None, datetime(2010, 7, 10), datetime(2010, 7, 11)],
        # The other way round: the known name in "Voornamen".
        ['Fictief, van', 'Bram', 'Abraham', '', '', None, datetime(2010, 7, 10), datetime(2010, 7, 11)],
    ])
    _, people = camps.read_participants(*open_sheet(path), 2010)
    assert people[0]['details']['passport_name'] == 'Johanna Maria'
    assert people[0]['alt_name'] == 'Johanna Proef'
    assert people[1]['alt_name'] == 'Bram van Fictief'
    assert people[1]['details']['passport_name'] == 'Bram'
    cursor = FakeCursor(members=[(1, 'Bram', 'van', 'Fictief')])
    counts = camps.import_participants(cursor, camps.MemberMatcher(cursor), tmp_path / '2010 Plaats' / 'r.xlsx',
                                       None, people, True, None, None)
    assert counts == (1, 1, 0)
    assert 'recognised by the given names: Abraham van Fictief = Bram van Fictief' in capsys.readouterr().out


def test_register_headings_and_errors(tmp_path):
    assert camps.register_heading('Begindatum:\xa0(Verplicht)') == 'begindatum'
    assert camps.register_heading('Naam\xa0(Verplicht)') == 'naam'
    assert camps.register_date('31/12/2010', 'openpyxl', None) == date(2010, 12, 31)
    assert camps.register_date('onbekend', 'openpyxl', None) is None
    assert camps.register_date(date(2010, 1, 1), 'openpyxl', None) == date(2010, 1, 1)
    # Headers but nobody with a start date.
    path = register_workbook(tmp_path / 'e.xlsx', [['Fictief', 'A', 'A', '1', '2', None, None, None]])
    workbook, kind = open_sheet(path)
    with pytest.raises(ValueError, match='without participants'):
        camps.read_participants(workbook, kind, 2010)


def test_register_end_before_start_counts_one_day(tmp_path):
    from datetime import datetime
    path = register_workbook(tmp_path / 'b.xlsx', [
        ['Fictief', 'L', 'Lot', '', '', None, datetime(2010, 7, 14), datetime(2010, 7, 12)],
    ], header_row=2)
    workbook, kind = open_sheet(path)
    _, people = camps.read_participants(workbook, kind, 2010)
    assert people[0]['days'] == {date(2010, 7, 14): 'on'}


def test_register_with_xlrd_serial_dates():
    class Book:
        datemode = 0
    assert camps.register_date(40369.0, 'xlrd', Book()) == date(2010, 7, 10)


def test_main_dry_run_writes_details_of_recognised_people_only(tmp_path, monkeypatch):
    from datetime import datetime
    folder = tmp_path / '2010 Plaats'
    folder.mkdir()
    path = register_workbook(folder / 'gegevens vrijwilligers.xlsx', [
        ['Fictief', 'Joris Pieter', 'Joop', '999999990', 'XX1234567', datetime(1970, 1, 2),
         datetime(2010, 7, 10), datetime(2010, 7, 13), 'Proeflaan 1, 1234 AB Teststad', 'Teststad'],
        ['Onbekend', 'Iemand', 'Iemand', '999999991', 'YY1', datetime(1980, 3, 4),
         datetime(2010, 7, 10), datetime(2010, 7, 11), 'Elders 2, 1234 AB Teststad', 'Elders'],
    ])
    cursor = FakeCursor(members=[(1, 'Joop', None, 'Fictief')])

    class Connection:
        def cursor(self):
            class Context:
                def __enter__(self_inner):
                    return cursor
                def __exit__(self_inner, *exc):
                    return False
            return Context()
        def rollback(self):
            pass
        def commit(self):
            raise AssertionError('dry-run must not commit')
        def close(self):
            pass

    monkeypatch.setattr(camps, 'UNMATCHED_DIR', tmp_path)
    monkeypatch.setattr(camps, 'read_secret', lambda _: 'x')
    monkeypatch.setattr(camps, 'get_db', lambda _: Connection())
    monkeypatch.setattr(sys, 'argv', ['import-avpvh-camps.py', str(path), '--dry-run',
                                      '--details-out', 'details.local.json'])
    with pytest.raises(SystemExit):
        camps.main()
    out = tmp_path / 'details.local.json'
    assert oct(out.stat().st_mode & 0o777) == '0o600'
    data = json.loads(out.read_text(encoding='utf-8'))
    assert data == {'people': [{
        'member_id': 1, 'name': 'Joop Fictief', 'camp': '2010 Plaats',
        'camp_start': '2010-07-10', 'camp_end': '2010-07-13',
        'address': 'Proeflaan 1, 1234 AB Teststad', 'birth_date': '1970-01-02', 'birth_place': 'Teststad',
        'passport_name': 'Joris Pieter',
    }]}
    assert '999999990' not in out.read_text(encoding='utf-8')
