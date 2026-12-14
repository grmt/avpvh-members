---
name: tenant-site
description: Turn a WordPress site on the shared stack into an avpvh-members tenant site (Authelia/LDAP login, members-only pages with groups), or change which pages and groups an existing tenant protects. Use when the user asks to protect pages behind a login, give a site member logins, add people or groups to a tenant site, or move a site from Content Control or password-protected pages to avpvh-members.
---

# Tenant site

Follow `TENANT-SETUP.md` in this repo; it is the recipe. This skill adds
what to ask and what not to do.

## First ask (one question at a time, only what is unknown)

1. Which site (domain, and the compose code such as `rsp` or `vp4042`)?
   Is it live? Everything except pvh is live; pvh serves the AVP site.
2. Which pages must be protected, and for which groups? Pages for all
   members go in as plain slugs; pages for a smaller group get their own
   group list.
3. Who may change the site (the admin group)? Often only the user.
4. Who needs an account, and do they use Google, Microsoft or a password?

## Then

- Read the site's current state before proposing anything: active
  plugins (Content Control, password-protected pages), the tenant file if
  there is one (`wp eval` with `AVPVH_Tenant_Config::current()`; the file
  itself may not be readable without sudo), and the plugin version.
- Write the plan as a short list: the `rechtspreker-tenant.sh` command,
  the tenant file keys to change, the LDAP entries and groups, the
  healthcheck and the test steps.
- Server steps (the script, LDAP writes, Authelia, nginx, secrets) belong
  to the docker-scripts session or the user; hand them over rather than
  running them from here.

## Never

- Change or deploy a live site, or write to LDAP, without the user's
  explicit go-ahead for that step.
- Put real names, addresses or secrets in this repo or a PR; use
  placeholders.
- Set or send passwords: people set their own via Authelia's reset flow.
- Switch off the old protection (Content Control, page passwords) before
  the healthcheck and the test steps pass.
