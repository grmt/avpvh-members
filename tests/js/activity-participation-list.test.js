// Activity picker + auto-toggle of "Tonen op de website" on create form.
import { afterEach, describe, expect, it, vi } from 'vitest';

async function load() {
    document.body.innerHTML = `
        <script type="application/json" id="avpvh-activity-picker-config">${JSON.stringify({
            activities: [{ id: 1, year: 2026, type: 'Weekend', label: 'Weekend (2026)' }],
        })}</script>
        <form id="avpvh-activity-picker-form">
            <select id="avpvh-activity-year-filter"><option value="0">Alle</option></select>
            <select id="avpvh-activity-type-filter"><option value="">Alle</option></select>
            <label hidden><input id="avpvh-activity-name-filter" type="search"></label>
            <select id="avpvh-activity-select" data-placeholder="Kies" data-empty="Leeg"></select>
            <button type="submit">Bekijken</button>
        </form>
        <select id="new_type_id">
            <option value="" data-default-show-on-site="0">--</option>
            <option value="2" data-default-show-on-site="1">Weekend</option>
            <option value="7" data-default-show-on-site="0">Contributie</option>
        </select>
        <input type="checkbox" id="new_show_on_site" value="1">
    `;
    vi.resetModules();
    await import('../../assets/activity-participation-list.js');
    document.dispatchEvent(new Event('DOMContentLoaded'));
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('new activity show_on_site default', () => {
    it('auto-checks show_on_site for agenda types and unchecks for internal types', async () => {
        await load();
        const typeSelect = document.getElementById('new_type_id');
        const showOnSite = document.getElementById('new_show_on_site');

        typeSelect.value = '2';
        typeSelect.dispatchEvent(new Event('change'));
        expect(showOnSite.checked).toBe(true);

        typeSelect.value = '7';
        typeSelect.dispatchEvent(new Event('change'));
        expect(showOnSite.checked).toBe(false);
    });

    it('stops overriding show_on_site once the user toggles it manually', async () => {
        await load();
        const typeSelect = document.getElementById('new_type_id');
        const showOnSite = document.getElementById('new_show_on_site');

        showOnSite.checked = true;
        showOnSite.dispatchEvent(new Event('change'));

        typeSelect.value = '7';
        typeSelect.dispatchEvent(new Event('change'));
        expect(showOnSite.checked).toBe(true);
    });
});
