import { afterEach, beforeAll, describe, expect, it } from 'vitest';

beforeAll(async () => {
    await import('../../assets/nav-auth.js');
});

afterEach(() => {
    document.body.innerHTML = '';
});

function renderMenu(overrides = {}) {
    document.body.innerHTML = `
        <header class="wp-block-template-part">
            <nav class="wp-block-navigation">
                <ul class="wp-block-navigation__container"></ul>
            </nav>
        </header>
        <script type="application/json" id="avpvh-auth-config"></script>
    `;
    document.getElementById('avpvh-auth-config').textContent = JSON.stringify({
        isLoggedIn: true,
        isActiveMember: true,
        hasDocSearchAccess: true,
        membersPageIds: [],
        userLabel: 'Testaccount',
        profileUrl: 'https://club.example.test/profiel/',
        loginUrl: 'https://club.example.test/inloggen/',
        logoutUrl: 'https://club.example.test/uitloggen/',
        addBlogUrl: '',
        ...overrides,
    });
    document.dispatchEvent(new Event('DOMContentLoaded'));
    return document.querySelector('.avpvh-auth-status');
}

describe('blog creation in the account menu', () => {
    it.each([
        ['default label', {}, 'Blog toevoegen'],
        ['configured label', { addBlog: 'Nieuw blogbericht' }, 'Nieuw blogbericht'],
    ])('shows a direct writing action with a %s and a decorative plus', (_case, labels, expectedLabel) => {
        const url = 'https://club.example.test/wp-admin/post-new.php';
        const menu = renderMenu({ addBlogUrl: url, labels });
        const actions = menu.querySelectorAll('.avpvh-auth-status__extra');
        expect(actions).toHaveLength(1);
        const link = actions[0].querySelector('a');
        expect(link.getAttribute('href')).toBe(url);
        const icon = link.querySelector('span[aria-hidden="true"]');
        expect(icon.textContent).toBe('+');
        // The extra visual cue must not become part of the spoken link label.
        const spokenLabel = link.cloneNode(true);
        spokenLabel.querySelector('[aria-hidden="true"]').remove();
        expect(spokenLabel.textContent).toBe(expectedLabel);
        expect(menu.querySelectorAll('a')).toHaveLength(3);
        expect(menu.querySelector('a').textContent).toBe('Mijn profiel');
    });

    it.each([
        ['a member without writing rights', { addBlogUrl: '' }],
        ['a guest, even with a writing URL in the config', {
            isLoggedIn: false,
            addBlogUrl: 'https://club.example.test/wp-admin/post-new.php',
        }],
    ])('hides the writing action for %s', (_case, config) => {
        const menu = renderMenu(config);
        expect(menu.querySelector('.avpvh-auth-status__extra')).toBeNull();
        expect(menu.querySelector('a[href*="post-new.php"]')).toBeNull();
        expect(menu.textContent).not.toContain('Blog toevoegen');
    });
});
