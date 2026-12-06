// The profile form's save messages (assets/registration.js): where they
// appear, how long they stay, and the field they point to. Fictitious data.
import $ from 'jquery';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

let reply;

/** Lets jQuery's ready handlers and pending callbacks run. */
async function settle() {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
}

/** The profile page as the shortcode renders it, then the script. */
async function load(extra = '') {
    document.body.innerHTML = `
        <div class="avpvh-member-profile-form">
            <form id="avpvh-profile-form" method="post">
                <input type="hidden" name="member_id" value="7">
                <fieldset class="avpvh-fields-grid"><legend>Persoonlijke gegevens</legend>
                    <input type="tel" id="phone" name="phone" value="0100000000">
                </fieldset>
                <fieldset class="avpvh-fields-grid"><legend>Noodcontact</legend>
                    <div class="avpvh-emergency-manual">
                        <input type="text" id="emergency_contact" name="emergency_contact" value="Fictief contact">
                        <input type="tel" id="emergency_phone" name="emergency_phone" value="">
                    </div>
                </fieldset>
                <button type="submit" class="button button-primary" disabled>Profiel bijwerken</button>
            </form>
        </div>${extra}
        <script type="application/json" id="avpvh-registration-config">${JSON.stringify({ ajaxUrl: '/wp-admin/admin-ajax.php', strings: {} })}</script>`;
    vi.resetModules();
    await import('../../assets/registration.js');
    await settle();
}

/** Changes a field and submits, as the member would. */
function save(name = 'phone', value = '') {
    $(`[name="${name}"]`).val(value).trigger('input');
    $('#avpvh-profile-form').trigger('submit');
}

const section = (name) => $(`[name="${name}"]`).parents('fieldset').last();

beforeEach(async () => {
    vi.stubGlobal('jQuery', $);
    vi.stubGlobal('$', $);
    vi.stubGlobal('location', { reload: vi.fn() });
    $.fx.off = true;
    Element.prototype.scrollIntoView = vi.fn();
    reply = { success: true, data: 'Profiel succesvol bijgewerkt!' };
    vi.spyOn($, 'ajax').mockImplementation((options) => {
        if (reply === 'network') {
            options.error();
        } else {
            options.success(reply);
        }
        options.complete();
    });
    await load();
});

afterEach(() => {
    $(window).off('resize');
    vi.useRealTimers();
    vi.unstubAllGlobals();
    $.fx.off = false;
});

describe('save messages', () => {
    it('starts with the second section closed and the button disabled', () => {
        expect(section('emergency_phone').hasClass('avpvh-collapsed')).toBe(true);
        expect($('button[type=submit]').prop('disabled')).toBe(true);
    });

    it('an error naming a field opens its section, marks and focuses the field, and stays', () => {
        vi.useFakeTimers();
        reply = { success: false, data: { message: 'Niet opgeslagen: vul ook het telefoonnummer van je noodcontact in.', field: 'emergency_phone' } };
        save();
        const $message = $('.error-message');
        expect($message.text()).toContain('Niet opgeslagen');
        expect($message.attr('role')).toBe('alert');
        expect($message.next().is('button[type=submit]')).toBe(true);
        const $field = $('#emergency_phone');
        expect(section('emergency_phone').hasClass('avpvh-collapsed')).toBe(false);
        expect($field.hasClass('avpvh-field-error')).toBe(true);
        expect($field.attr('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe($field[0]);
        expect($field[0].scrollIntoView).toHaveBeenCalled();
        vi.advanceTimersByTime(10000);
        expect($('.error-message')).toHaveLength(1);

        $field.val('0600000000').trigger('input');
        expect($field.hasClass('avpvh-field-error')).toBe(false);
        expect($field.attr('aria-invalid')).toBeUndefined();
    });

    it('an error naming no field is scrolled into view', () => {
        reply = { success: false, data: 'Dit lid kan niet als noodcontact gekozen worden.' };
        save();
        expect($('.error-message').text()).toBe('Dit lid kan niet als noodcontact gekozen worden.');
        expect($('.error-message')[0].scrollIntoView).toHaveBeenCalled();
    });

    it('a warning: saved, no reload, the field pointed out, the button disabled again', () => {
        vi.useFakeTimers();
        reply = { success: true, data: { message: 'Profiel bijgewerkt. Let op: je noodcontact heeft nog geen telefoonnummer; vul dat hieronder aan.', field: 'emergency_phone', warning: true } };
        save();
        expect($('.warning-message').attr('role')).toBe('alert');
        expect($('#emergency_phone').hasClass('avpvh-field-error')).toBe(true);
        expect($('button[type=submit]').prop('disabled')).toBe(true);
        vi.advanceTimersByTime(10000);
        expect($('.warning-message')).toHaveLength(1);
        expect(location.reload).not.toHaveBeenCalled();
    });

    it('a success shows briefly, then the page reloads', () => {
        vi.useFakeTimers();
        save();
        expect($('.success-message').text()).toBe('Profiel succesvol bijgewerkt!');
        expect($('.success-message').attr('role')).toBe('status');
        vi.advanceTimersByTime(1999);
        expect(location.reload).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(location.reload).toHaveBeenCalledOnce();
        expect($('.success-message')).toHaveLength(1);
        vi.advanceTimersByTime(3000);
        expect($('.success-message')).toHaveLength(0);
    });

    it.each([
        [true, '.success-message', 'Profiel succesvol bijgewerkt!'],
        [false, '.error-message', 'Er is een fout opgetreden.'],
    ])('uses the fallback message when success=%s and the response has no data', (success, selector, message) => {
        vi.useFakeTimers();
        reply = { success };
        save();
        expect($(selector).text()).toBe(message);
    });

    it('marks a field in an already open section without closing it', () => {
        reply = { success: false, data: { message: 'Controleer je telefoonnummer.', field: 'phone' } };
        save();
        expect(section('phone').hasClass('avpvh-collapsed')).toBe(false);
        expect($('#phone').attr('aria-invalid')).toBe('true');
        expect(document.activeElement).toBe($('#phone')[0]);
    });

    it('keeps an unknown field error visible and renders its message as text', () => {
        reply = { success: false, data: { message: '<strong>Controleer je gegevens.</strong>', field: 'unknown_field' } };
        save();
        expect($('.error-message').text()).toBe('<strong>Controleer je gegevens.</strong>');
        expect($('.error-message strong')).toHaveLength(0);
        expect($('.error-message')[0].scrollIntoView).toHaveBeenCalled();
    });

    it('a failed request says so', () => {
        reply = 'network';
        save();
        expect($('.error-message').text()).toBe('Opslaan van het profiel is mislukt. Probeer het opnieuw.');
    });

    it('a new save replaces the previous message', () => {
        reply = { success: false, data: { message: 'Eerste fout' } };
        save('phone', '1');
        reply = { success: false, data: { message: 'Tweede fout' } };
        save('phone', '2');
        expect($('.error-message').text()).toBe('Tweede fout');
        expect($('.error-message')).toHaveLength(1);
    });

    it('folds sibling shortcode blocks into profile sections with trimmed headings', async () => {
        await load('<div class="avbk-balance" id="saldo"><h3>  Contributie  </h3><table><tr><td>OK</td></tr></table></div>');
        const $folded = $('.avpvh-member-profile-form fieldset.avbk-balance');
        expect($folded).toHaveLength(1);
        expect($folded.find('> legend .avpvh-section-title').text()).toBe('Contributie');
    });
});
