// Login-form and nav-auth URL safety checks (assets/login-form.js, assets/nav-auth.js).
import { afterEach, describe, expect, it, vi } from 'vitest';

afterEach(() => {
    document.body.innerHTML = '';
});

describe('login-form safeUrl handling', () => {
    it('renders safe http/https login links and blocks unsafe protocols or invalid URLs', async () => {
        document.body.innerHTML = `
            <div id="avpvh-login-options"></div>
            <script type="application/json" id="avpvh-login-config">${JSON.stringify({
                hasGoogle: true,
                hasMicrosoft: true,
                loginUrls: {
                    google: 'https://club.example.test/oauth/google',
                    microsoft: 'javascript:alert(1)',
                },
                autheliaUrl: 'http://[invalid',
                labels: {},
            })}</script>
        `;
        vi.resetModules();
        await import('../../assets/login-form.js');
        document.dispatchEvent(new Event('DOMContentLoaded'));

        expect(document.querySelector('.avpvh-login-google').getAttribute('href')).toBe('https://club.example.test/oauth/google');
        expect(document.querySelector('.avpvh-login-microsoft').getAttribute('href')).toBe('#');
        expect(document.querySelector('.avpvh-login-password').getAttribute('href')).toBe('#');
    });

    it('blocks non-string URLs in login-form', async () => {
        document.body.innerHTML = `
            <div id="avpvh-login-options"></div>
            <script type="application/json" id="avpvh-login-config">${JSON.stringify({
                hasGoogle: false,
                hasMicrosoft: false,
                autheliaUrl: null,
                labels: {},
            })}</script>
        `;
        vi.resetModules();
        await import('../../assets/login-form.js');
        document.dispatchEvent(new Event('DOMContentLoaded'));

        expect(document.querySelector('.avpvh-login-password').getAttribute('href')).toBe('#');
    });
});

describe('nav-auth safeUrl handling', () => {
    it('allows safe http/https menu URLs and blocks javascript:, malformed and non-string URLs', async () => {
        document.body.innerHTML = `
            <header class="wp-block-template-part">
                <nav class="wp-block-navigation">
                    <ul class="wp-block-navigation__container"></ul>
                </nav>
            </header>
            <script type="application/json" id="avpvh-auth-config">${JSON.stringify({
                isLoggedIn: true,
                isActiveMember: true,
                hasDocSearchAccess: true,
                membersPageIds: [],
                docSearchPageId: 0,
                userLabel: 'Anna Voorbeeld',
                profileUrl: 'https://club.example.test/leden/profiel/',
                paymentsUrl: 'javascript:alert(1)',
                membershipApplicationUrl: 'http://[invalid',
                logoutUrl: null,
                labels: {},
            })}</script>
        `;
        vi.resetModules();
        await import('../../assets/nav-auth.js');
        document.dispatchEvent(new Event('DOMContentLoaded'));

        const hrefs = Array.from(document.querySelectorAll('.wp-block-navigation__submenu-container a')).map((a) => a.getAttribute('href'));
        expect(hrefs).toEqual(['https://club.example.test/leden/profiel/', '#', '#', '#']);
    });
});
