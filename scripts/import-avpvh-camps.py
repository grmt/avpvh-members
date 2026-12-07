#!/usr/bin/env python3
"""
Import the AVP-PvH camp's special "totaal inschrijvingen" grid into the
current activity-participation tables.

This is deliberately not a generic spreadsheet importer. The camp overview
has a fixed, calculation-heavy layout:

  - row 3: month headings;
  - row 5: day numbers;
  - column D from row 17: participant names, mixed with category rows;
  - columns E-T: day status (normally "n", "on" or "?");
  - columns W/X/Y/Z: nawacht, two note fields and diet.

Camps up to 2014 have no such sheet. Their registrations are in the older
form's "Inschrijving" sheet: a header cell "VOORNAAM & ACHTERNAAM" (column A
or B), day numbers to its right on the same row, month headings two rows
above, then one participant per row. Columns after the day grid are found by
their heading ("nachten", "nawacht", "opmerkingen", "eetopmerkingen"/"dieet").
The 2015-2018 overviews do have a "totaal inschrijvingen" sheet, but in that
older shape (the header in column B or C, left of the fixed grid's column D),
so they are read the same way. Each workbook's layout is detected from its
sheets.

The 2010 camp only has the volunteer register for the authorities ("gegevens
vrijwilligers"): one header row with "Naam", "Voornaam", "Begindatum" and
"Einddatum", one person per row. Each night from the start date is "n", the
end date "on". Someone not found by "Voornaam" is tried by the first
"Voornamen" too (some rows have the names the other way round). With
--details-out, the "adres", "Geboortedatum" and
"Geboorteplaats" columns of recognised people, and "Voornamen" as passport
name (given names only, as the administration keeps it), go to a local file for
scripts/apply-register-details.php. The register's national ID and identity
card numbers, and its other columns, are never read. Pass that workbook as
the source; a directory import does not pick it.

The source may be one overview workbook or an archive directory. Directory
imports consider filenames containing "overzicht". A camp directory without
any overview falls back to its top-level workbooks whose name contains
"inschrijvingen" or "algemeen" (the older collected registration lists);
per-person forms and blank templates are not matched. Of a workbook that is
also there as an exported copy ("x.xlsx" next to "x.xlsx.xlsx"), only the
most recently modified one is read. --latest selects the
most recently modified overview. Re-running updates existing participation
and replaces its day grid, so the operation is idempotent.

Unmatched names can be written to an ignored local file with
--unmatched-out (dry-run or not), next to this script: one entry per person, with a proposed
split into first name, tussenvoegsel and last name and the camps they were
on. After review, scripts/create-camp-visitors.php creates them as
Bezoeker, and a second import then matches them.

Usage:
    python3 import-avpvh-camps.py /path/to/Opgravingen/ --dry-run
    python3 import-avpvh-camps.py /path/to/Opgravingen/ --dry-run \
        --unmatched-out camp-unmatched.local.json
    python3 import-avpvh-camps.py /path/to/Opgravingen/ --latest

Dependencies:
    pip install pymysql openpyxl requests xlrd
"""

import argparse
import json
import os
import re
import sys
from collections import defaultdict
from datetime import date
from pathlib import Path

import openpyxl

try:
    import xlrd
    HAS_XLRD = True
except ImportError:
    HAS_XLRD = False

from _avpvh_import_common import (
    SECRET_FILE,
    TUSSENVOEGSEL_PREFIXES,
    WP_PREFIX,
    get_db,
    read_secret,
)

SHEET_NAME = 'totaal inschrijvingen'
SUPPORTED_SUFFIXES = {'.xls', '.xlsx'}

MONTH_ROW = 3
DAY_ROW = 5
FIRST_PARTICIPANT_ROW = 17
LAST_PARTICIPANT_ROW = 250
NAME_COLUMN = 4       # D
FIRST_DAY_COLUMN = 5  # E
LAST_DAY_COLUMN = 20  # T
NAWACHT_COLUMN = 23   # W
NOTES_COLUMNS = (24, 25)  # X, Y
DIET_COLUMN = 26      # Z

LEGACY_SHEET_NAME = 'inschrijving'
LEGACY_NAME_HEADER = 'voornaam & achternaam'
LEGACY_HEADER_SEARCH_ROWS = 20
LEGACY_HEADER_SEARCH_COLUMNS = 4
LEGACY_LIST_NAME = re.compile(r'inschrijvingen|algemeen', re.IGNORECASE)

# Volunteer register: heading (casefolded, without trailing colon) => field.
# Nothing else in that sheet is read.
REGISTER_HEADERS = {
    'naam': 'last_name',
    'voornaam': 'first_name',
    'begindatum': 'start',
    'einddatum': 'end',
}
# Read only with --details-out, for people who were recognised.
REGISTER_DETAIL_HEADERS = {
    'adres': 'address',
    'geboortedatum': 'birth_date',
    'geboorteplaats': 'birth_place',
}
# The official given names: a second chance to recognise someone whose
# "Voornaam" is not the name they are known by, and their passport name.
REGISTER_GIVEN_NAMES_HEADING = 'voornamen'
REGISTER_HEADER_SEARCH_ROWS = 5

DUTCH_MONTHS = {
    'januari': 1,
    'februari': 2,
    'maart': 3,
    'april': 4,
    'mei': 5,
    'juni': 6,
    'juli': 7,
    'augustus': 8,
    'september': 9,
    'oktober': 10,
    'november': 11,
    'december': 12,
}


def workbook_paths(source: Path, latest: bool) -> list[Path]:
    if source.is_file():
        if source.suffix.lower() not in SUPPORTED_SUFFIXES:
            raise SystemExit(f'ERROR: unsupported workbook type: {source}')
        return [source]
    if not source.is_dir():
        raise SystemExit(f'ERROR: source does not exist: {source}')

    workbooks = sorted(
        path for path in source.rglob('*')
        if path.is_file()
        and path.suffix.lower() in SUPPORTED_SUFFIXES
        and not path.name.startswith('~$')
    )
    paths = [path for path in workbooks if 'overzicht' in path.name.casefold()]
    if latest:
        if not paths:
            raise SystemExit(f'ERROR: no camp overview XLS/XLSX files found under {source}')
        return [max(paths, key=lambda path: path.stat().st_mtime)]

    def camp_dir(path: Path) -> Path:
        return source / path.relative_to(source).parts[0]

    camps_with_overview = {camp_dir(path) for path in paths}
    paths += [
        path for path in workbooks
        if path.parent != source
        and path.parent == camp_dir(path)
        and path.parent not in camps_with_overview
        and LEGACY_LIST_NAME.search(path.name)
    ]
    if not paths:
        raise SystemExit(f'ERROR: no camp overview XLS/XLSX files found under {source}')
    return sorted(drop_exported_copies(paths))


def drop_exported_copies(paths: list[Path]) -> list[Path]:
    """Keep one of "x.xlsx" and its copy "x.xlsx.xlsx": the newest."""
    newest: dict[tuple[Path, str], Path] = {}
    for path in paths:
        stem = path.name
        while Path(stem).suffix.lower() in SUPPORTED_SUFFIXES:
            stem = Path(stem).stem
        key = (path.parent, stem.casefold())
        kept = newest.get(key)
        if kept is None or path.stat().st_mtime > kept.stat().st_mtime:
            newest[key] = path
    return list(newest.values())


def extract_year_activity(path: Path) -> tuple[int | None, str, str]:
    """The archive's parent directory is the authoritative camp identity.

    "2021 Goeblange III" gives year 2021, kenmerk "Goeblange III" and the
    activity name "Goeblange": Kamp activities are named after the place
    only, like the ones entered in the admin.
    """
    year = None
    for value in (path.parent.name, path.stem):
        match = re.search(r'\b(19|20)\d{2}\b', value)
        if match:
            year = int(match.group())
            break
    kenmerk = re.sub(r'\b(19|20)\d{2}\b', '', path.parent.name).strip(' _-')
    words = kenmerk.split()
    if len(words) > 1 and re.fullmatch(r'[IVX]+', words[-1]):
        words = words[:-1]
    activity_name = ' '.join(words) or kenmerk
    return year, activity_name, kenmerk


def open_workbook(path: Path):
    if path.suffix.lower() == '.xlsx':
        return openpyxl.load_workbook(path, data_only=True), 'openpyxl'
    if HAS_XLRD:
        return xlrd.open_workbook(str(path)), 'xlrd'
    print(f'  SKIP (.xls requires xlrd): {path}')
    return None, None


def get_camp_sheet(workbook, workbook_type: str):
    if workbook_type == 'openpyxl':
        names = {name.strip().casefold(): name for name in workbook.sheetnames}
        exact = names.get(SHEET_NAME)
        return workbook[exact] if exact else None
    for index in range(workbook.nsheets):
        sheet = workbook.sheet_by_index(index)
        if sheet.name.strip().casefold() == SHEET_NAME:
            return sheet
    return None


def cell_value(sheet, workbook_type: str, row: int, column: int):
    if workbook_type == 'openpyxl':
        return sheet.cell(row=row, column=column).value
    if row > sheet.nrows or column > sheet.ncols:
        return None
    return sheet.cell_value(row - 1, column - 1)


def cell_text(sheet, workbook_type: str, row: int, column: int) -> str:
    value = cell_value(sheet, workbook_type, row, column)
    if value is None:
        return ''
    if isinstance(value, float) and value.is_integer():
        value = int(value)
    return str(value).strip()


def camp_date_columns(sheet, workbook_type: str, campaign_year: int) -> dict[int, date]:
    """Build column-to-date mapping from the two-level month/day heading."""
    first_month = None
    column_days = []
    for column in range(FIRST_DAY_COLUMN, LAST_DAY_COLUMN + 1):
        month_label = cell_text(sheet, workbook_type, MONTH_ROW, column).casefold()
        if month_label:
            month = DUTCH_MONTHS.get(month_label)
            if month is None:
                raise ValueError(f'unknown month heading {month_label!r} in column {column}')
            if first_month is None:
                first_month = month

        raw_day = cell_value(sheet, workbook_type, DAY_ROW, column)
        if first_month is None or raw_day in (None, ''):
            continue
        try:
            column_days.append((column, int(float(raw_day))))
        except (TypeError, ValueError) as error:
            raise ValueError(
                f'invalid camp day {raw_day!r} in row {DAY_ROW}, column {column}'
            ) from error

    result = dates_from_day_numbers(column_days, first_month, campaign_year)
    if not result:
        raise ValueError('no camp dates found in rows 3 and 5, columns E-T')
    return result


def parse_bool(value: str) -> int:
    return int(value.strip().casefold() not in ('', '0', 'nee', 'no', 'false', 'n.v.t.'))


TRAILING_NOTE = re.compile(r'\s*\([^()]*\)$')


def person_name(sheet_name: str) -> str:
    """The name without a trailing note: "Fictief Proef (aspirant)" -> "Fictief Proef"."""
    return TRAILING_NOTE.sub('', ' '.join(sheet_name.split()))


def normalized_full_name(value: str) -> str:
    return re.sub(r'[^\w]+', ' ', value.casefold(), flags=re.UNICODE).strip()


class MemberMatcher:
    """Match exact full names and refuse duplicate/ambiguous matches.

    Besides each member's official name, the name variants recorded for
    them (Naamvarianten on Ledendetail: old spellings, maiden names, ...)
    are matched too.
    """

    def __init__(self, cursor):
        self.by_name = defaultdict(set)
        cursor.execute(
            f'SELECT id, first_name, suffix, last_name FROM {WP_PREFIX}avm_members'
        )
        for row in cursor.fetchall():
            self._add(*row)
        cursor.execute(
            f'SELECT member_id, first_name, suffix, last_name '
            f'FROM {WP_PREFIX}avm_member_name_aliases'
        )
        for row in cursor.fetchall():
            self._add(*row)

    def _add(self, member_id, first_name, suffix, last_name) -> None:
        first_name = first_name or ''
        suffix = suffix or ''
        last_name = last_name or ''
        variants = {
            f'{first_name} {suffix} {last_name}',
            f'{first_name} {last_name}',
            f'{last_name}, {first_name}',
            f'{last_name}, {first_name} {suffix}',
        }
        for variant in variants:
            self.by_name[normalized_full_name(variant)].add(int(member_id))

    def find(self, full_name: str) -> tuple[int | None, str]:
        matches = self.by_name.get(normalized_full_name(full_name), set())
        if len(matches) == 1:
            return next(iter(matches)), 'matched'
        return None, 'ambiguous' if matches else 'unmatched'


SUFFIX_WORDS = sorted(
    (prefix.split() for prefix in TUSSENVOEGSEL_PREFIXES),
    key=len, reverse=True,
)


def _suffix_at(words: list[str], start: int) -> list[str] | None:
    """The tussenvoegsel starting at words[start], when a last name follows."""
    lowered = [word.casefold() for word in words[start:]]
    return next(
        (candidate for candidate in SUFFIX_WORDS
         if len(lowered) > len(candidate) and lowered[:len(candidate)] == candidate),
        None,
    )


def _split_last_name_first(name: str) -> tuple[str, str, str]:
    """"Proef, Fictief van den" -> Fictief / van den / Proef."""
    last, _, rest = (part.strip() for part in name.partition(','))
    words = rest.split()
    for candidate in SUFFIX_WORDS:
        size = len(candidate)
        if len(words) > size and [word.casefold() for word in words[-size:]] == candidate:
            return ' '.join(words[:-size]), ' '.join(words[-size:]), last
    return ' '.join(words), '', last


def _split_first_name_first(name: str) -> tuple[str, str, str]:
    """"Fictief van den Proef" -> Fictief / van den / Proef."""
    words = name.split()
    for start in range(1, len(words) - 1):
        candidate = _suffix_at(words, start)
        if candidate:
            end = start + len(candidate)
            return ' '.join(words[:start]), ' '.join(words[start:end]), ' '.join(words[end:])
    return (words[0] if words else ''), '', ' '.join(words[1:])


def split_full_name(full_name: str) -> dict:
    """Propose first name, tussenvoegsel and last name for a sheet name.

    "Fictief van den Proef" and "Proef, Fictief van den" both give
    Fictief / van den / Proef. Without a tussenvoegsel the first word is
    the first name. The proposal needs a human look ("review": True) when
    it is a guess: more than two words without a tussenvoegsel, or an
    abbreviation such as "v.d.", which is never expanded.
    """
    name = ' '.join(full_name.split())
    split = _split_last_name_first if ',' in name else _split_first_name_first
    first, suffix, last = split(name)
    guessed = not suffix and len(name.replace(',', ' ').split()) > 2
    abbreviated = bool(re.search(r'[./]', name))
    return {
        'first_name': first,
        'suffix': suffix,
        'last_name': last,
        'review': guessed or abbreviated or not first or not last,
    }


UNMATCHED_DIR = Path(__file__).resolve().parent
UNMATCHED_NAME = re.compile(r'[\w-]+\.local\.json')


def unmatched_path(file_name: str) -> Path:
    """The file for --unmatched-out: a bare *.local.json name, next to this script.

    Only a file name is accepted, never a path, and it must match
    scripts/*.local.* so Git ignores it (it holds names of real people).
    """
    base = os.path.basename(file_name)
    if base != file_name or not UNMATCHED_NAME.fullmatch(base):
        raise SystemExit(
            'ERROR: --unmatched-out and --details-out take a file name like '
            'camp-unmatched.local.json (no directory); it is written next to this script'
        )
    return UNMATCHED_DIR / base


def write_unmatched(path: Path, unknown: dict) -> None:
    """Write the collected unmatched people as JSON for create-camp-visitors.php."""
    people = []
    for entry in sorted(unknown.values(), key=lambda e: normalized_full_name(e['name'])):
        people.append({
            'name': entry['name'],
            **split_full_name(entry['name']),
            'camps': sorted(entry['camps']),
            'create': True,
        })
    path.write_text(json.dumps({'status': 'visitor', 'people': people},
                               ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    print(f'Wrote {len(people)} unmatched people to {path}')


def write_details(path: Path, details: dict) -> None:
    """Address and birth details of recognised people, readable by the owner only."""
    people = [details[member_id] for member_id in sorted(details)]
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        handle.write(json.dumps({'people': people}, ensure_ascii=False, indent=2) + '\n')
    os.chmod(path, 0o600)
    print(f'Wrote details of {len(people)} people to {path}')


def get_kamp_type_id(cursor) -> int:
    cursor.execute(
        f'SELECT id FROM {WP_PREFIX}avm_activity_types WHERE LOWER(name) = LOWER(%s)',
        ('Kamp',),
    )
    row = cursor.fetchone()
    if not row:
        raise RuntimeError('activity type "Kamp" does not exist')
    return int(row[0])


def get_or_create_activity(cursor, name: str, year: int, kenmerk: str,
                           kamp_type_id: int, dates: list[date],
                           dry_run: bool) -> tuple[int | None, bool]:
    """Return (activity_id, usable) for the year's Kamp activity.

    There is one camp a year, so an existing Kamp activity of that year is
    reused whatever its name. With several, the one named like the camp
    folder wins; otherwise the workbook is not imported (usable False).
    A new activity gets the place name, the folder as kenmerk and the
    grid's first and last day. In a dry-run it is only announced
    (activity_id None, usable True).
    """
    cursor.execute(
        f'SELECT id, name FROM {WP_PREFIX}avm_activities '
        'WHERE type_id = %s AND year = %s ORDER BY id',
        (kamp_type_id, year),
    )
    existing = [(int(activity_id), existing_name) for activity_id, existing_name in cursor.fetchall()]
    if len(existing) > 1:
        existing = [row for row in existing if row[1].casefold() == name.casefold()]
        if len(existing) != 1:
            print(f'  SKIP: several Kamp activities in {year}, none uniquely named {name!r}')
            return None, False
    if existing:
        activity_id, existing_name = existing[0]
        print(f'  using Kamp activity id={activity_id} {existing_name!r}')
        return activity_id, True

    # name+year is unique over all activity types.
    cursor.execute(
        f'SELECT id FROM {WP_PREFIX}avm_activities WHERE name = %s AND year = %s',
        (name, year),
    )
    if cursor.fetchone():
        print(f'  SKIP: a non-Kamp activity {name!r} ({year}) already exists')
        return None, False
    if dry_run:
        print(f'  [dry-run] would create Kamp activity: {name} ({year}), kenmerk {kenmerk!r}')
        return None, True
    cursor.execute(
        f'''INSERT INTO {WP_PREFIX}avm_activities
            (name, type_id, year, kenmerk, start_date, end_date)
            VALUES (%s, %s, %s, %s, %s, %s)''',
        (name, kamp_type_id, year, kenmerk,
         min(dates).isoformat(), max(dates).isoformat()),
    )
    activity_id = int(cursor.lastrowid)
    print(f'  created activity id={activity_id}')
    return activity_id, True


def save_participation(cursor, member_id: int, activity_id: int,
                       fields: dict[str, object]) -> int:
    columns = ['member_id', 'activity_id', *fields]
    placeholders = ', '.join(['%s'] * len(columns))
    updates = [f'{column} = VALUES({column})' for column in fields]
    updates.append('id = LAST_INSERT_ID(id)')
    cursor.execute(
        f'''INSERT INTO {WP_PREFIX}avm_activity_participation
            ({', '.join(columns)}) VALUES ({placeholders})
            ON DUPLICATE KEY UPDATE {', '.join(updates)}''',
        [member_id, activity_id, *fields.values()],
    )
    return int(cursor.lastrowid)


def replace_participation_days(cursor, participation_id: int,
                               days: dict[date, str]) -> None:
    cursor.execute(
        f'DELETE FROM {WP_PREFIX}avm_activity_participation_days '
        'WHERE participation_id = %s',
        (participation_id,),
    )
    for day, status in days.items():
        status = status.strip()[:10]
        if not status:
            continue
        cursor.execute(
            f'''INSERT INTO {WP_PREFIX}avm_activity_participation_days
                (participation_id, date, status) VALUES (%s, %s, %s)''',
            (participation_id, day.isoformat(), status),
        )


def note_unmatched(unknown: dict, name: str, path: Path) -> None:
    entry = unknown.setdefault(normalized_full_name(name), {'name': name, 'camps': set()})
    entry['camps'].add(path.parent.name)


def person_details(member_id: int, name: str, path: Path, participant: dict) -> dict:
    """One --details-out entry: who, which camp and when, and the register's details."""
    return {
        'member_id': member_id,
        'name': name,
        'camp': path.parent.name,
        'camp_start': min(participant['days']).isoformat(),
        'camp_end': max(participant['days']).isoformat(),
        **participant['details'],
    }


def save_attendance(cursor, member_id: int, activity_id: int, participant: dict) -> None:
    participation_id = save_participation(cursor, member_id, activity_id, {
        'nights': participant['nights'],
        'nawacht': participant['nawacht'],
        'diet': participant['diet'],
        'notes': participant['notes'],
    })
    replace_participation_days(cursor, participation_id, participant['days'])


def participant_rows(sheet, workbook_type: str, date_columns: dict[int, date]):
    """Yield actual people while ignoring the grid's summary/category rows."""
    for row in range(FIRST_PARTICIPANT_ROW, LAST_PARTICIPANT_ROW + 1):
        name = cell_text(sheet, workbook_type, row, NAME_COLUMN)
        if not name:
            continue

        days = {
            day: cell_text(sheet, workbook_type, row, column)
            for column, day in date_columns.items()
        }
        nawacht = cell_text(sheet, workbook_type, row, NAWACHT_COLUMN)
        notes = [
            cell_text(sheet, workbook_type, row, column)
            for column in NOTES_COLUMNS
        ]
        diet = cell_text(sheet, workbook_type, row, DIET_COLUMN)

        # Category labels and totals have a value in D but no registration
        # data in the camp-specific input columns.
        if not any(days.values()) and not nawacht and not any(notes) and not diet:
            continue

        yield {
            'name': name,
            'days': days,
            'nights': sum(status.casefold() == 'n' for status in days.values()),
            'nawacht': parse_bool(nawacht),
            'notes': '\n'.join(note for note in notes if note) or None,
            'diet': diet or None,
        }


def sheet_size(sheet, workbook_type: str) -> tuple[int, int]:
    if workbook_type == 'openpyxl':
        return sheet.max_row, sheet.max_column
    return sheet.nrows, sheet.ncols


def is_number(value) -> bool:
    return isinstance(value, (int, float)) and not isinstance(value, bool)


def get_legacy_sheet(workbook, workbook_type: str):
    """Return (sheet, header_row, name_column) of the older registration form."""
    if workbook_type == 'openpyxl':
        names = {name.strip().casefold(): name for name in workbook.sheetnames}
        exact = names.get(LEGACY_SHEET_NAME)
        sheet = workbook[exact] if exact else None
    else:
        sheet = next(
            (workbook.sheet_by_index(index) for index in range(workbook.nsheets)
             if workbook.sheet_by_index(index).name.strip().casefold() == LEGACY_SHEET_NAME),
            None,
        )
    if sheet is None:
        return None
    header = find_name_header(sheet, workbook_type)
    return (sheet, *header) if header else None


def find_name_header(sheet, workbook_type: str) -> tuple[int, int] | None:
    """Row and column of the first "VOORNAAM & ACHTERNAAM" header cell."""
    rows, columns = sheet_size(sheet, workbook_type)
    for row in range(1, min(rows, LEGACY_HEADER_SEARCH_ROWS) + 1):
        for column in range(1, min(columns, LEGACY_HEADER_SEARCH_COLUMNS) + 1):
            text = cell_text(sheet, workbook_type, row, column).casefold()
            if text.startswith(LEGACY_NAME_HEADER):
                return row, column
    return None


def legacy_date_columns(sheet, workbook_type: str, header_row: int,
                        name_column: int, campaign_year: int) -> dict[int, date]:
    """Day numbers follow the name header; months are two rows above."""
    _, columns = sheet_size(sheet, workbook_type)
    day_columns = []
    for column in range(name_column + 1, columns + 1):
        if not is_number(cell_value(sheet, workbook_type, header_row, column)):
            break
        day_columns.append(column)
    if not day_columns:
        raise ValueError(f'no day numbers right of the name header in row {header_row}')

    month_row = header_row - 2
    months = {}
    for column in day_columns:
        label = cell_text(sheet, workbook_type, month_row, column).casefold()
        if label:
            if label not in DUTCH_MONTHS:
                raise ValueError(f'unknown month heading {label!r} in column {column}')
            months[column] = DUTCH_MONTHS[label]
    if not months:
        raise ValueError(f'no month headings in row {month_row}')

    column_days = [(column, int(cell_value(sheet, workbook_type, header_row, column)))
                   for column in day_columns]
    return dates_from_day_numbers(column_days, months[min(months)], campaign_year)


def dates_from_day_numbers(column_days, first_month: int,
                           campaign_year: int) -> dict[int, date]:
    """Date each (column, day number) pair, starting in first_month.

    Month headings sit on merged cells and need not line up with the month
    break (2021 has "Augustus" over 31 July), so only the first one is used;
    after that a day number lower than the previous one starts the next month.
    """
    result = {}
    current_month = first_month
    current_year = campaign_year
    previous_day = None
    for column, day in column_days:
        if previous_day is not None and day < previous_day:
            current_month += 1
            if current_month > 12:
                current_month, current_year = 1, current_year + 1
        previous_day = day
        try:
            result[column] = date(current_year, current_month, day)
        except ValueError as error:
            raise ValueError(f'invalid camp day {day} in column {column}') from error
    return result


def legacy_label_columns(sheet, workbook_type: str, header_row: int,
                         last_day_column: int) -> dict[str, list[int]]:
    """Find nights/notes/diet columns after the day grid by their headings."""
    _, columns = sheet_size(sheet, workbook_type)
    found = {'nights': [], 'nawacht': [], 'notes': [], 'diet': []}
    for column in range(last_day_column + 1, columns + 1):
        label = ' '.join(
            cell_text(sheet, workbook_type, row, column)
            for row in range(max(1, header_row - 2), header_row + 1)
        ).casefold()
        if 'eetopmerking' in label or 'dieet' in label:
            found['diet'].append(column)
        elif 'opmerking' in label:
            found['notes'].append(column)
        elif 'nawacht' in label:
            found['nawacht'].append(column)
        elif 'nachten' in label:
            found['nights'].append(column)
    return found


def legacy_participant_rows(sheet, workbook_type: str, header_row: int,
                            name_column: int, date_columns: dict[int, date]):
    """Yield people from the older form, skipping per-day total rows."""
    rows, _ = sheet_size(sheet, workbook_type)
    labels = legacy_label_columns(sheet, workbook_type, header_row, max(date_columns))

    def texts(row: int, columns: list[int]) -> list[str]:
        return [
            cell_text(sheet, workbook_type, row, column) for column in columns
            if cell_text(sheet, workbook_type, row, column)
            and not is_number(cell_value(sheet, workbook_type, row, column))
        ]

    for row in range(header_row + 1, rows + 1):
        name = cell_text(sheet, workbook_type, row, name_column)
        if not name or name.casefold().startswith(('totaal', LEGACY_NAME_HEADER)):
            continue
        # Summary rows ("Volwassenen", "Kinders", ...) hold counts per day.
        if any(is_number(cell_value(sheet, workbook_type, row, column))
               for column in date_columns):
            continue

        days = {
            day: cell_text(sheet, workbook_type, row, column)
            for column, day in date_columns.items()
        }
        notes = texts(row, labels['notes'])
        diet = texts(row, labels['diet'])
        if not any(days.values()) and not notes and not diet:
            continue

        nights = None
        for column in labels['nights']:
            value = cell_value(sheet, workbook_type, row, column)
            if is_number(value):
                nights = int(value)
                break
        if nights is None:
            nights = sum(
                bool(status) and status.casefold() != 'on' and '?' not in status
                for status in days.values()
            )

        yield {
            'name': name,
            'days': days,
            'nights': nights,
            'nawacht': max((parse_bool(text) for text in texts(row, labels['nawacht'])), default=0),
            'notes': '\n'.join(notes) or None,
            'diet': '; '.join(diet) or None,
        }


def register_heading(text: str) -> str:
    """'Naam\xa0(Verplicht)' and 'Begindatum:\xa0(Verplicht)' -> 'naam', 'begindatum'."""
    text = re.sub(r'\(.*', '', text.replace('\xa0', ' '))
    return text.strip(' :').casefold()


def all_sheets(workbook, workbook_type: str) -> list:
    if workbook_type == 'openpyxl':
        return list(workbook.worksheets)
    return [workbook.sheet_by_index(index) for index in range(workbook.nsheets)]


def register_columns(sheet, workbook_type: str, row: int) -> dict[str, int]:
    """{field: column} for the register headings found in one row (first one wins)."""
    _, columns = sheet_size(sheet, workbook_type)
    found = {}
    for column in range(1, columns + 1):
        heading = register_heading(cell_text(sheet, workbook_type, row, column))
        field = REGISTER_HEADERS.get(heading) or REGISTER_DETAIL_HEADERS.get(heading)
        if heading == REGISTER_GIVEN_NAMES_HEADING:
            field = 'given_names'
        if field:
            found.setdefault(field, column)
    return found


def get_register_sheet(workbook, workbook_type: str):
    """Return (sheet, header_row, {field: column}) of a volunteer register."""
    for sheet in all_sheets(workbook, workbook_type):
        rows, _ = sheet_size(sheet, workbook_type)
        for row in range(1, min(rows, REGISTER_HEADER_SEARCH_ROWS) + 1):
            found = register_columns(sheet, workbook_type, row)
            if all(field in found for field in REGISTER_HEADERS.values()):
                return sheet, row, found
    return None


def register_date(value, workbook_type: str, workbook) -> date | None:
    if hasattr(value, 'date') and callable(value.date):
        return value.date()
    if isinstance(value, date):
        return value
    if is_number(value) and workbook_type == 'xlrd':
        return xlrd.xldate_as_datetime(value, workbook.datemode).date()
    match = re.fullmatch(r'(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})', str(value or '').strip())
    if match:
        day, month, year = (int(part) for part in match.groups())
        return date(year, month, day)
    return None


def register_rows(workbook, sheet, workbook_type: str, header_row: int,
                  columns: dict[str, int]):
    """Yield people from a volunteer register: name and the days they were there."""
    rows, _ = sheet_size(sheet, workbook_type)
    for row in range(header_row + 1, rows + 1):
        first = cell_text(sheet, workbook_type, row, columns['first_name'])
        last = register_surname(cell_text(sheet, workbook_type, row, columns['last_name']))
        start = register_date(cell_value(sheet, workbook_type, row, columns['start']), workbook_type, workbook)
        end = register_date(cell_value(sheet, workbook_type, row, columns['end']), workbook_type, workbook)
        if not (first or last) or start is None:
            continue
        days = register_days(start, end)
        person = {
            'name': f'{first} {last}'.strip(),
            'days': days,
            'nights': len(days) - 1,
            'nawacht': 0,
            'notes': None,
            'diet': None,
        }
        given = cell_text(sheet, workbook_type, row, columns['given_names']) if 'given_names' in columns else ''
        if given and given.split()[0].casefold() != first.casefold():
            person['alt_name'] = f'{given.split()[0]} {last}'.strip()
        details = register_details(workbook, sheet, workbook_type, row, columns)
        if given:
            details['passport_name'] = given
        if any(details.values()):
            person['details'] = details
        yield person


def register_surname(value: str) -> str:
    """"Horen, van" -> "van Horen": the register puts the tussenvoegsel after a comma."""
    surname, _, prefix = value.partition(',')
    return f'{prefix.strip()} {surname.strip()}'.strip()


def register_days(start: date, end: date | None) -> dict[date, str]:
    """Each night from the start date "n", the end date "on"; an end before the start is the start."""
    end = end if end and end >= start else start
    days = {}
    day = start
    while day < end:
        days[day] = 'n'
        day = date.fromordinal(day.toordinal() + 1)
    days[end] = 'on'
    return days


def register_details(workbook, sheet, workbook_type: str, row: int,
                     columns: dict[str, int]) -> dict[str, str]:
    """Address, birth date (ISO) and birthplace of one row, for the columns present."""
    details = {}
    for field in REGISTER_DETAIL_HEADERS.values():
        if field == 'birth_date' and field in columns:
            born = register_date(cell_value(sheet, workbook_type, row, columns[field]), workbook_type, workbook)
            details[field] = born.isoformat() if born else ''
        elif field in columns:
            details[field] = cell_text(sheet, workbook_type, row, columns[field])
    return details


def read_register(workbook, workbook_type: str):
    register = get_register_sheet(workbook, workbook_type)
    if register is None:
        return None
    sheet, header_row, columns = register
    participants = list(register_rows(workbook, sheet, workbook_type, header_row, columns))
    if not participants:
        raise ValueError('volunteer register without participants')
    all_days = sorted({day for person in participants for day in person['days']})
    return dict(enumerate(all_days)), participants


def read_participants(workbook, workbook_type: str, year: int):
    """Return (date_columns, participants) for whichever layout the workbook has."""
    sheet = get_camp_sheet(workbook, workbook_type)
    header = find_name_header(sheet, workbook_type) if sheet is not None else None
    if sheet is not None and (header is None or header[1] >= NAME_COLUMN):
        date_columns = camp_date_columns(sheet, workbook_type, year)
        return date_columns, participant_rows(sheet, workbook_type, date_columns)

    # The 2015-2018 overviews: a camp sheet in the older form's shape.
    legacy = (sheet, *header) if sheet is not None else get_legacy_sheet(workbook, workbook_type)
    if legacy is None:
        register = read_register(workbook, workbook_type)
        if register is not None:
            return register
        raise ValueError(
            f'neither sheet {SHEET_NAME!r} nor a {LEGACY_SHEET_NAME!r} sheet '
            f'with a {LEGACY_NAME_HEADER!r} header'
        )
    sheet, header_row, name_column = legacy
    date_columns = legacy_date_columns(sheet, workbook_type, header_row, name_column, year)
    return date_columns, legacy_participant_rows(
        sheet, workbook_type, header_row, name_column, date_columns
    )


def import_file(cursor, matcher: MemberMatcher, path: Path,
                kamp_type_id: int, dry_run: bool,
                unknown: dict | None = None,
                details: dict | None = None) -> tuple[int, int, int]:
    year, activity_name, kenmerk = extract_year_activity(path)
    if not year:
        print(f'  SKIP (no year found in camp directory or filename): {path}')
        return 0, 0, 0

    workbook, workbook_type = open_workbook(path)
    if not workbook:
        return 0, 0, 0
    try:
        date_columns, participants = read_participants(workbook, workbook_type, year)
    except ValueError as error:
        print(f'  SKIP ({error}): {path}')
        return 0, 0, 0

    print(
        f'\n{path.name} -> activity={activity_name!r}, year={year}, '
        f'dates={min(date_columns.values())}..{max(date_columns.values())}'
    )
    activity_id, usable = get_or_create_activity(
        cursor, activity_name, year, kenmerk, kamp_type_id,
        list(date_columns.values()), dry_run
    )
    if not usable:
        return 0, 0, 0

    imported, unmatched, ambiguous = import_participants(
        cursor, matcher, path, activity_id, participants, dry_run, unknown, details
    )
    print(f'  imported/updated={imported} unmatched={unmatched} ambiguous={ambiguous}')
    return imported, unmatched, ambiguous


def import_participants(cursor, matcher: MemberMatcher, path: Path,
                        activity_id: int | None, participants, dry_run: bool,
                        unknown: dict | None, details: dict | None) -> tuple[int, int, int]:
    """Match each participant and save their attendance; returns the counts."""
    imported = unmatched = ambiguous = 0
    for participant in participants:
        name = person_name(participant['name'])
        member_id, result = matcher.find(name)
        if not member_id and participant.get('alt_name'):
            member_id, alt_result = matcher.find(person_name(participant['alt_name']))
            if member_id:
                print(f'  recognised by the given names: {name} = {participant["alt_name"]}')
            elif alt_result == 'ambiguous':
                result = alt_result
        if not member_id:
            print(f'  {result.upper()}: {name}')
            unmatched += result == 'unmatched'
            ambiguous += result == 'ambiguous'
            if result == 'unmatched' and unknown is not None:
                note_unmatched(unknown, name, path)
            continue

        if details is not None and participant.get('details'):
            details[member_id] = person_details(member_id, name, path, participant)
        if not dry_run and activity_id is not None:
            save_attendance(cursor, member_id, activity_id, participant)
        imported += 1
    return imported, unmatched, ambiguous


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('source', type=Path,
                        help='Camp overview workbook or archive directory')
    parser.add_argument('--latest', action='store_true',
                        help='Import only the newest camp overview workbook')
    parser.add_argument('--dry-run', action='store_true')
    parser.add_argument('--unmatched-out', metavar='NAME.local.json',
                        help='Write unmatched people to this file next to the script, '
                             'for create-camp-visitors.php')
    parser.add_argument('--details-out', metavar='NAME.local.json',
                        help='Volunteer register: write recognised people\'s address and '
                             'birth details to this file next to the script, for '
                             'apply-register-details.php')
    args = parser.parse_args()
    unmatched_out = unmatched_path(args.unmatched_out) if args.unmatched_out else None
    details_out = unmatched_path(args.details_out) if args.details_out else None

    paths = workbook_paths(args.source, args.latest)
    print(f'Found {len(paths)} camp overview workbook(s)')
    connection = get_db(read_secret(SECRET_FILE))
    totals = [0, 0, 0]
    unknown = {} if unmatched_out else None
    details = {} if details_out else None
    try:
        with connection.cursor() as cursor:
            kamp_type_id = get_kamp_type_id(cursor)
            matcher = MemberMatcher(cursor)
            for path in paths:
                result = import_file(cursor, matcher, path, kamp_type_id,
                                     args.dry_run, unknown, details)
                totals = [left + right for left, right in zip(totals, result)]
        if args.dry_run:
            connection.rollback()
            print('\nDry-run complete - no changes written.')
        else:
            connection.commit()
            print('\nCommitted.')
    except Exception:
        connection.rollback()
        raise
    finally:
        connection.close()

    if unknown is not None:
        write_unmatched(unmatched_out, unknown)
    if details is not None:
        write_details(details_out, details)
    print(
        f'Total: imported/updated={totals[0]} '
        f'unmatched={totals[1]} ambiguous={totals[2]}'
    )
    if totals[1] or totals[2]:
        sys.exit(2)


if __name__ == '__main__':
    main()
