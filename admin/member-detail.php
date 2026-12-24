<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- this is a single-execution admin-page template (included once per request via AVPVH_Admin::render_*()), not shared library code; its top-level variables are effectively function-local to this one include, not a real global-namespace collision risk
if (!AVPVH_Roles::can_manage_members()) {
    wp_die(esc_html__('Geen toegang.', 'avpvh-members'));
}

$member_id = absint(wp_unslash($_GET['id'] ?? 0));
$member    = $member_id ? AVPVH_DB::get_member($member_id) : null;
if (!$member) {
    $search  = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
    $results = $search ? AVPVH_DB::get_members(['search' => $search]) : [];
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Ledendetail', 'avpvh-members'); ?></h1>
        <form method="get">
            <input type="hidden" name="page" value="avpvh-member-detail">
            <p class="search-box">
                <label class="screen-reader-text" for="avpvh-member-search"><?php esc_html_e('Naam of e-mail', 'avpvh-members'); ?></label>
                <input type="search" id="avpvh-member-search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php echo esc_attr__('Naam of e-mail', 'avpvh-members'); ?>">
                <button type="submit" class="button"><?php esc_html_e('Zoeken', 'avpvh-members'); ?></button>
            </p>
        </form>
        <?php if ($search && !$results) : ?>
            <p><?php esc_html_e('Geen leden gevonden.', 'avpvh-members'); ?></p>
        <?php elseif ($results) : ?>
            <table class="wp-list-table widefat striped" style="max-width:600px">
                <thead><tr><th><?php esc_html_e('Naam', 'avpvh-members'); ?></th><th><?php esc_html_e('E-mail', 'avpvh-members'); ?></th><th><?php esc_html_e('Status', 'avpvh-members'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($results as $r) :
                    $url = add_query_arg(['page' => 'avpvh-member-detail', 'id' => $r->id], admin_url('admin.php'));
                ?>
                    <tr>
                        <td><a href="<?php echo esc_url($url); ?>"><?php echo esc_html(avpvh_format_name($r, 'list')); ?></a></td>
                        <td><?php echo esc_html($r->email); ?></td>
                        <td><?php echo esc_html(AVPVH_Roles::get_status_label($r->status)); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
    return;
}

$addresses  = AVPVH_DB::get_addresses($member_id);
$name_aliases = AVPVH_DB::get_name_aliases($member_id);
$alias_error  = sanitize_key(wp_unslash($_GET['alias_error'] ?? ''));
$alias_notice = !empty($_GET['alias_saved']) || !empty($_GET['alias_deleted']) || $alias_error !== '';
$today        = current_time('Y-m-d');
// Ended addresses only with "Ledenbeheer: oude adressen" (Paginarechten).
$may_see_history = AVPVH_Roles::can_view_address_history();
$visible_addresses = AVPVH_Roles::visible_addresses($addresses, $today);
$hidden_old_addresses = count($addresses) - count($visible_addresses);
$addresses = $visible_addresses;
$address_section_open = sanitize_key(wp_unslash($_GET['section'] ?? '')) === 'addresses'
    || !empty($_GET['address_updated']) || !empty($_GET['address_confirmed']) || !empty($_GET['address_deleted'])
    || !empty($_GET['address_error']);
$current_address_count = count(array_filter(
    $addresses,
    static fn(object $a): bool => (!$a->valid_from || $a->valid_from <= $today) && (!$a->valid_until || $a->valid_until >= $today)
));
$activities = AVPVH_DB::get_activities_for_member($member_id);
$identities = AVPVH_DB::get_member_identities($member_id);
$all_flags  = AVPVH_DB::get_all_flags();
$member_flag_ids = wp_list_pluck(AVPVH_DB::get_flags_for_member($member_id), 'id');
$active_tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'contact'));
$updated    = !empty($_GET['updated']);
$created    = !empty($_GET['created']);
$identity_ok = !empty($_GET['identity_ok']);
$identity_deleted = !empty($_GET['identity_deleted']);
$identity_primary = !empty($_GET['identity_primary']);
$identity_error = sanitize_key(wp_unslash($_GET['identity_error'] ?? ''));
$identity_marked_incorrect = !empty($_GET['identity_marked_incorrect']);
$identity_marked_correct = !empty($_GET['identity_marked_correct']);
$mail_choice_saved = !empty($_GET['mail_choice_saved']);

$tab_url = fn(string $tab): string => add_query_arg(
    ['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => $tab],
    admin_url('admin.php')
);

// Sync-to-directory action — displayName only. 'email' isn't included: $member->email
// is always read straight from OpenLDAP itself (member_select()'s u.email), so
// sending it back would be a no-op; real changes go through the "E-mail"
// field's own "Wijzigen" button above, or "Maak primair" on an Inlogadres.
// Saving a name change on the profile page now syncs displayName
// automatically (see handle_save_profile()) — this button mainly exists to
// catch up any record that drifted before that existed, or as a manual fallback.
$sync_msg = null;
$sync_ok  = false;
if (!empty($_GET['sync_lldap']) && check_admin_referer('avpvh_sync_lldap_' . $member_id)) {
    $result = AVPVH_Directory::update_user($member->lldap_user_id, [
        'display_name' => avpvh_format_name($member),
    ]);
    $sync_ok  = !is_wp_error($result);
    $sync_msg = $sync_ok ? __('Naam bijgewerkt in het account.', 'avpvh-members') : sprintf(/* translators: %s: error message from the directory */ __('Bijwerken van het account is mislukt: %s', 'avpvh-members'), $result->get_error_message());
}
?>
<div class="wrap avpvh-member-detail">
    <h1><?php echo esc_html(avpvh_format_name($member, 'list')); ?></h1>
    <p class="avpvh-member-detail-actions">
    <a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-members'], admin_url('admin.php'))); ?>">&larr; <?php esc_html_e('Terug naar ledenlijst', 'avpvh-members'); ?></a>
    <?php if ($may_see_history) : ?>
        <span>&nbsp;|&nbsp;</span>
        <a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-address-review', 'member_id' => $member_id], admin_url('admin.php')) . '#persoon-' . (int) $member_id); ?>"><?php esc_html_e('Adresvragen', 'avpvh-members'); ?></a>
    <?php endif; ?>
    <span>&nbsp;|&nbsp;</span>
    <a href="<?php echo esc_url(add_query_arg(['member_id' => $member_id], method_exists('AVPVH_Nav_Auth', 'profile_url') ? AVPVH_Nav_Auth::profile_url() : home_url('/member-profile/'))); ?>"
       class="button button-small"><?php esc_html_e('Bewerk profiel', 'avpvh-members'); ?></a>
    <span>&nbsp;|&nbsp;</span>
    <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => $active_tab, 'sync_lldap' => '1'], admin_url('admin.php')), 'avpvh_sync_lldap_' . $member_id)); ?>"
       class="button button-small" title="<?php echo esc_attr__('Meestal niet nodig — een naamwijziging op het profiel werkt het account al automatisch bij. Vooral bedoeld voor een lid van vóór die automatische koppeling.', 'avpvh-members'); ?>"><?php esc_html_e('Naam bijwerken in account', 'avpvh-members'); ?></a>
    <?php if (current_user_can('manage_options') && $member->status === 'visitor') : ?>
        <span>&nbsp;|&nbsp;</span>
        <a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-delete-visitor', 'id' => $member_id], admin_url('admin.php'))); ?>" class="button button-small"><?php esc_html_e('Definitief verwijderen', 'avpvh-members'); ?></a>
    <?php endif; ?>
    <?php if (AVPVH_Roles::can_merge_members()) : ?>
        <span>&nbsp;|&nbsp;</span>
        <a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-merge-members', 'keep' => $member_id], admin_url('admin.php'))); ?>"
           class="button button-small" title="<?php echo esc_attr__('Een dubbel ledenrecord samenvoegen met dit lid', 'avpvh-members'); ?>"><?php esc_html_e('Dubbel lid samenvoegen', 'avpvh-members'); ?></a>
    <?php endif; ?>
    </p>

    <?php if ($updated) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Bijgewerkt.', 'avpvh-members'); ?></p></div>
    <?php endif; ?>
    <?php if ($created) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Persoon aangemaakt.', 'avpvh-members'); ?></p></div>
    <?php endif; ?>
    <?php if ($identity_ok) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('E-mailadres gekoppeld.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_deleted) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('E-mailadres verwijderd.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_primary) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Primaire identiteit aangepast.', 'avpvh-members'); ?></p></div>
    <?php elseif ($mail_choice_saved) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Keuze voor de mail opgeslagen.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_error === 'mail_choice') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Dat adres kan niet gekozen worden. Kies een adres dat niet als onjuist gemarkeerd staat.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_marked_incorrect) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Adres gemarkeerd als onjuist: er gaat geen mail meer naartoe.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_marked_correct) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Markering onjuist weggehaald.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_error === 'not_marked') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Markeren is niet gelukt. Probeer het opnieuw.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_error === 'limiet') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Dit lid heeft al het maximale aantal van 3 e-mailadressen.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_error === 'onvolledig') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Vul een e-mailadres in.', 'avpvh-members'); ?></p></div>
    <?php elseif ($identity_error === 'laatste') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Dit adres kan niet weg: verwijder eerst de aliassen eronder.', 'avpvh-members'); ?></p></div>
    <?php elseif (sanitize_key(wp_unslash($_GET['address_error'] ?? '')) === 'open') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Niet opgeslagen: er kan maar één adres doorlopen tot heden. Geef eerst het andere doorlopende adres een einddatum.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['address_updated'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Adres bijgewerkt.', 'avpvh-members'); ?></p></div>
    <?php elseif (sanitize_key(wp_unslash($_GET['archive_access'] ?? '')) === 'saved') : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Archieftoegang opgeslagen.', 'avpvh-members'); ?></p></div>
    <?php elseif (sanitize_key(wp_unslash($_GET['archive_access'] ?? '')) === 'error') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Archieftoegang niet opgeslagen: alleen voor ex-leden.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['address_confirmed'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Adres bevestigd.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['address_deleted'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Adres verwijderd.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['alias_saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Naamvariant toegevoegd.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['alias_deleted'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Naamvariant verwijderd.', 'avpvh-members'); ?></p></div>
    <?php elseif ($alias_error === 'onvolledig') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Vul voor een naamvariant minstens voornaam en achternaam in.', 'avpvh-members'); ?></p></div>
    <?php elseif ($alias_error === 'eigen-naam') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Deze naamvariant valt samen met de officiële naam van dit lid en is daarom niet nodig.', 'avpvh-members'); ?></p></div>
    <?php elseif ($alias_error === 'dubbel') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Dit lid heeft deze naamvariant al.', 'avpvh-members'); ?></p></div>
    <?php elseif ($alias_error !== '') : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Naamvariant kon niet worden opgeslagen.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['death_saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p>
            <?php esc_html_e('Overlijdensdatum opgeslagen.', 'avpvh-members'); ?>
            <?php if (absint(wp_unslash($_GET['addresses_closed'] ?? 0))) : ?>
                <?php echo esc_html(sprintf(/* translators: %d: number of addresses */ __('%d adres(sen) afgesloten op die datum.', 'avpvh-members'), (int) $_GET['addresses_closed'])); ?>
            <?php endif; ?>
            <?php if (absint(wp_unslash($_GET['addresses_later'] ?? 0))) : ?>
                <strong><?php echo esc_html(sprintf(/* translators: %d: number of addresses */ __('%d adres(sen) begint pas ná die datum; kijk die na.', 'avpvh-members'), (int) $_GET['addresses_later'])); ?></strong>
            <?php endif; ?>
        </p></div>
    <?php elseif (!empty($_GET['flags_saved']) && !empty($_GET['bestuur_stripped'])) : ?>
        <div class="notice notice-warning is-dismissible"><p><?php esc_html_e('Kenmerken opgeslagen. Dit lid is daardoor uit het bestuur en alle bestuursrollen gehaald en lopende delegaties zijn beëindigd. Vergeet de KVK niet als diegene daar als bestuurder staat.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['flags_saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Kenmerken opgeslagen.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['email_updated'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('E-mailadres bijgewerkt.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['email_error'])) : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Kon e-mailadres niet bijwerken (ongeldig adres, of fout bij het bijwerken van het account).', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['groups_saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Groepen bijgewerkt.', 'avpvh-members'); ?></p></div>
    <?php elseif (!empty($_GET['groups_error'])) : ?>
        <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Groepen konden niet (volledig) worden bijgewerkt — zie het serverlog.', 'avpvh-members'); ?></p></div>
    <?php endif; ?>
    <?php AVPVH_Member_Status::render_notice(); ?>
    <?php if ($sync_msg) : ?>
        <div class="notice notice-<?php echo $sync_ok ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html($sync_msg); ?></p></div>
    <?php endif; ?>

    <nav class="nav-tab-wrapper" style="margin-top:1em">
        <a href="<?php echo esc_url($tab_url('contact')); ?>" class="nav-tab <?php echo $active_tab === 'contact' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Contact & Adressen', 'avpvh-members'); ?></a>
        <a href="<?php echo esc_url($tab_url('activities')); ?>" class="nav-tab <?php echo $active_tab === 'activities' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Activiteiten', 'avpvh-members'); ?></a>
        <a href="<?php echo esc_url($tab_url('fees')); ?>"    class="nav-tab <?php echo $active_tab === 'fees'    ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Contributie', 'avpvh-members'); ?></a>
        <a href="<?php echo esc_url($tab_url('relationships')); ?>" class="nav-tab <?php echo $active_tab === 'relationships' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Relaties', 'avpvh-members'); ?></a>
    </nav>

    <?php if ($active_tab === 'contact') : ?>
    <h2><?php esc_html_e('Contactgegevens', 'avpvh-members'); ?></h2>
    <table class="form-table">
        <tr><th><?php esc_html_e('Gebruikersnaam', 'avpvh-members'); ?></th><td><code><?php echo esc_html($member->lldap_user_id); ?></code></td></tr>
        <tr><th><?php esc_html_e('Voornaam', 'avpvh-members'); ?></th><td><?php echo esc_html($member->first_name); ?></td></tr>
        <tr><th><?php esc_html_e('Tussenvoegsel', 'avpvh-members'); ?></th><td><?php echo esc_html($member->suffix ?: '—'); ?></td></tr>
        <tr><th><?php esc_html_e('Achternaam', 'avpvh-members'); ?></th><td><?php echo esc_html($member->last_name); ?></td></tr>
        <tr><th><?php esc_html_e('Paspoortnaam', 'avpvh-members'); ?></th><td><?php echo esc_html($member->passport_name ?: '—'); ?></td></tr>
        <tr>
            <th><?php esc_html_e('Voorletters', 'avpvh-members'); ?></th>
            <td>
                <?php echo esc_html($member->initials ?: '—'); ?>
                <?php $mismatch = avpvh_initials_mismatch($member); ?>
                <?php if ($mismatch) : ?>
                    <br><span style="color:#b32d2e;font-weight:600">&#9888; <?php echo esc_html(sprintf(/* translators: %s: name derived from the passport name */ __('Komt niet overeen met de paspoortnaam (die geeft %s).', 'avpvh-members'), $mismatch)); ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th><?php esc_html_e('E-mail', 'avpvh-members'); ?></th>
            <td>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:.5rem;align-items:center"
                    data-avpvh-confirm="<?php echo esc_attr(__('Contactadres van het account wijzigen?', 'avpvh-members')); ?>">
                    <?php wp_nonce_field('avpvh_update_email'); ?>
                    <input type="hidden" name="action" value="avpvh_update_email">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                    <label class="screen-reader-text" for="avpvh-member-email"><?php esc_html_e('E-mailadres', 'avpvh-members'); ?></label>
                    <input type="email" id="avpvh-member-email" name="email" value="<?php echo esc_attr($member->email); ?>" class="regular-text">
                    <button type="submit" class="button button-small"><?php esc_html_e('Wijzigen', 'avpvh-members'); ?></button>
                </form>
                <p class="description"><?php echo esc_html(sprintf(/* translators: %s: account username */ __('Dit is het contactadres van het account zelf, los van de Inlogadressen hieronder — al wordt het automatisch bijgewerkt naar het adres dat daar als primair wordt ingesteld. Leeg laten en opslaan zet het om naar een placeholder-adres (%s@avpvh.local), hetzelfde als bij een lid zonder echt e-mailadres.', 'avpvh-members'), $member->lldap_user_id)); ?></p>
            </td>
        </tr>
        <?php AVPVH_Member_Status::render_status_row($member); ?>
        <tr><th><?php esc_html_e('Telefoon', 'avpvh-members'); ?></th><td><?php echo esc_html($member->phone); ?></td></tr>
        <tr><th><?php esc_html_e('Mobiel', 'avpvh-members'); ?></th><td><?php echo esc_html($member->mobile); ?></td></tr>
        <tr><th><?php esc_html_e('Noodcontact', 'avpvh-members'); ?></th><td><?php echo esc_html(AVPVH_Member_Merge::field_display($member, 'emergency_contact')); ?></td></tr>
        <tr>
            <th><?php esc_html_e('Geboortedatum', 'avpvh-members'); ?></th>
            <td>
                <?php if (!empty($member->birth_date)) : ?>
                    <?php echo esc_html($member->birth_date); ?>
                <?php elseif (!empty($member->birth_year)) : ?>
                    <?php echo esc_html($member->birth_year); ?> <span style="color:#777"><?php esc_html_e('(alleen geboortejaar bekend)', 'avpvh-members'); ?></span>
                <?php else : ?>
                    &mdash;
                <?php endif; ?>
            </td>
        </tr>
        <tr><th><?php esc_html_e('Geboorteplaats', 'avpvh-members'); ?></th><td><?php echo esc_html(($member->birth_place ?? '') !== '' ? $member->birth_place : '—'); ?></td></tr>
        <tr>
            <th><?php esc_html_e('Overleden', 'avpvh-members'); ?></th>
            <td>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
                    <?php wp_nonce_field('avpvh_set_death_date'); ?>
                    <input type="hidden" name="action" value="avpvh_set_death_date">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr((string) $member_id); ?>">
                    <label class="screen-reader-text" for="avpvh-death-date"><?php esc_html_e('Overlijdensdatum', 'avpvh-members'); ?></label>
                    <input type="date" id="avpvh-death-date" name="death_date" value="<?php echo esc_attr((string) ($member->death_date ?? '')); ?>">
                    <button type="submit" class="button button-small"><?php esc_html_e('Opslaan', 'avpvh-members'); ?></button>
                </form>
                <p class="description"><?php esc_html_e('Met een datum krijgt het lid het kenmerk Overleden (en wordt ex-lid), en eindigen alle adressen op die dag. Leeg maken haalt alleen de datum weg.', 'avpvh-members'); ?></p>
            </td>
        </tr>
        <tr><th><?php esc_html_e('Scholier/student', 'avpvh-members'); ?></th><td><?php echo match (true) {
            !empty($member->is_student) => esc_html__('Ja', 'avpvh-members'),
            !empty($member->non_student_confirmed) => esc_html__('Nee, bevestigd', 'avpvh-members'),
            default => esc_html__('Nog niet gecontroleerd', 'avpvh-members'),
        }; ?></td></tr>
        <tr><th><?php esc_html_e('Lid sinds', 'avpvh-members'); ?></th><td><?php echo esc_html($member->joined_year ?: '—'); ?></td></tr>
        <tr><th><?php esc_html_e('Vertrokken', 'avpvh-members'); ?></th><td><?php echo esc_html($member->left_year ?: '—'); ?></td></tr>
        <?php if ($member->status === 'inactive' || !empty($member->archive_access)) :
            $years_hint = AVPVH_DB::suggest_membership_years($member_id);
            $from_value = (int) ($member->joined_year ?: ($years_hint['from'] ?? 0));
            $to_value   = (int) ($member->left_year ?: ($years_hint['to'] ?? 0));
        ?>
        <tr>
            <th><?php esc_html_e('Archieftoegang', 'avpvh-members'); ?></th>
            <td>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:.5em;align-items:center;flex-wrap:wrap">
                    <?php wp_nonce_field('avpvh_archive_access'); ?>
                    <input type="hidden" name="action" value="avpvh_archive_access">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr((string) $member_id); ?>">
                    <label><input type="checkbox" name="archive_access" value="1" <?php checked(!empty($member->archive_access)); ?>>
                        <?php esc_html_e('Mag berichten en foto\'s zien uit de jaren', 'avpvh-members'); ?></label>
                    <label class="screen-reader-text" for="avpvh-archive-from"><?php esc_html_e('Lid sinds', 'avpvh-members'); ?></label>
                    <input type="number" id="avpvh-archive-from" name="from_year" min="1950" max="<?php echo esc_attr(wp_date('Y')); ?>" style="width:6em" value="<?php echo $from_value ? esc_attr((string) $from_value) : ''; ?>">
                    <?php esc_html_e('t/m', 'avpvh-members'); ?>
                    <label class="screen-reader-text" for="avpvh-archive-to"><?php esc_html_e('Vertrokken', 'avpvh-members'); ?></label>
                    <input type="number" id="avpvh-archive-to" name="to_year" min="1950" max="<?php echo esc_attr(wp_date('Y')); ?>" style="width:6em" value="<?php echo $to_value ? esc_attr((string) $to_value) : ''; ?>">
                    <button type="submit" class="button button-small"><?php esc_html_e('Opslaan', 'avpvh-members'); ?></button>
                </form>
                <p class="description">
                    <?php esc_html_e('De jaren worden opgeslagen als "Lid sinds" en "Vertrokken". Zonder vinkje, of zonder beide jaren, ziet een ex-lid geen berichten en foto\'s.', 'avpvh-members'); ?>
                    <?php if ($years_hint && (!$member->joined_year || !$member->left_year)) : ?>
                        <?php echo esc_html(sprintf(
                            /* translators: 1: first year, 2: last year */
                            __('Voorstel uit contributie en activiteiten: %1$d t/m %2$d.', 'avpvh-members'),
                            $years_hint['from'],
                            $years_hint['to']
                        )); ?>
                    <?php endif; ?>
                </p>
            </td>
        </tr>
        <?php endif; ?>
    </table>

    <details class="avpvh-detail-section" name="avpvh-detail-section">
    <summary><h2><?php esc_html_e('Inlogadressen', 'avpvh-members'); ?></h2></summary>
    <div style="overflow-x:auto">
    <table class="wp-list-table widefat striped">
        <thead><tr><th><?php esc_html_e('Provider', 'avpvh-members'); ?></th><th><?php esc_html_e('E-mail', 'avpvh-members'); ?></th><th><?php esc_html_e('Geverifieerd', 'avpvh-members'); ?></th><th><?php esc_html_e('Eerste login', 'avpvh-members'); ?></th><th><?php esc_html_e('Laatste login', 'avpvh-members'); ?></th><th><?php esc_html_e('Primair', 'avpvh-members'); ?></th><th><?php esc_html_e('Actie', 'avpvh-members'); ?></th></tr></thead>
        <tbody>
        <?php if (!$identities) : ?>
            <tr><td colspan="7"><?php esc_html_e('Geen gekoppelde adressen.', 'avpvh-members'); ?></td></tr>
        <?php else : foreach ($identities as $identity) :
            $login_stats = AVPVH_DB::get_login_stats_for_email($identity->email);
        ?>
            <tr>
                <td><?php echo esc_html(AVPVH_Member_Profile_Sections::login_methods($identity)); ?></td>
                <td><?php AVPVH_Member_Profile_Sections::render_identity_email($identity); ?></td>
                <td>
                    <?php if ($identity->verified_at) : ?>
                        <?php esc_html_e('Ja', 'avpvh-members'); ?>
                    <?php else : ?>
                        <span style="color:#b32d2e;font-weight:600"><?php esc_html_e('Nee (door beheerder toegevoegd)', 'avpvh-members'); ?></span>
                    <?php endif; ?>
                </td>
                <td><?php echo $login_stats->first_login ? esc_html(wp_date('d-m-Y H:i', strtotime($login_stats->first_login))) : '—'; ?></td>
                <td><?php echo $login_stats->last_login ? esc_html(wp_date('d-m-Y H:i', strtotime($login_stats->last_login))) : '—'; ?></td>
                <td><?php echo $identity->is_primary ? esc_html__('Ja', 'avpvh-members') : esc_html__('Nee', 'avpvh-members'); ?></td>
                <td>
                    <?php if (!$identity->is_primary && empty($identity->alias_of) && empty($identity->is_incorrect)) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-right:.5rem"
                        title="<?php echo esc_attr__('Wordt ook het contactadres van het account hierboven, los van waarmee wordt ingelogd.', 'avpvh-members'); ?>">
                        <?php wp_nonce_field('avpvh_primary_identity'); ?>
                        <input type="hidden" name="action" value="avpvh_primary_identity">
                        <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                        <input type="hidden" name="identity_id" value="<?php echo esc_attr($identity->id); ?>">
                        <button type="submit" class="button button-small"><?php esc_html_e('Maak primair', 'avpvh-members'); ?></button>
                    </form>
                    <?php endif; ?>
                    <?php if (!AVPVH_DB::can_delete_identity($identities, (int) $identity->id, true)) : ?>
                    <span class="description" title="<?php esc_attr_e('Verwijder eerst de aliassen van dit adres.', 'avpvh-members'); ?>"><?php esc_html_e('Niet verwijderbaar', 'avpvh-members'); ?></span>
                    <?php else : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block"
                        data-avpvh-confirm="<?php echo esc_attr($identity->is_primary ? __('Dit is het primaire adres. Een ander adres van het lid wordt primair; is er geen, dan heeft het lid geen e-mailadres meer. Doorgaan?', 'avpvh-members') : __('Dit e-mailadres verwijderen?', 'avpvh-members')); ?>">
                        <?php wp_nonce_field('avpvh_delete_identity'); ?>
                        <input type="hidden" name="action" value="avpvh_delete_identity">
                        <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                        <input type="hidden" name="identity_id" value="<?php echo esc_attr($identity->id); ?>">
                        <button type="submit" class="button button-small"><?php esc_html_e('Verwijder', 'avpvh-members'); ?></button>
                    </form>
                    <?php endif; ?>
                    <?php AVPVH_Member_Profile_Sections::render_incorrect_form($member_id, $identity); ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
    </div>

    <?php AVPVH_Member_Profile_Sections::render_mail_choice($member, $identities, true); ?>

    <h3 style="margin-top:1rem"><?php esc_html_e('Nieuw e-mailadres koppelen', 'avpvh-members'); ?></h3>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="form-table">
        <?php wp_nonce_field('avpvh_add_identity'); ?>
        <input type="hidden" name="action" value="avpvh_add_identity">
        <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
        <table class="form-table">
            <tr>
                <th><label for="identity_email"><?php esc_html_e('E-mail', 'avpvh-members'); ?></label></th>
                <td>
                    <input type="email" id="identity_email" name="email" class="regular-text" value="">
                    <p class="description"><?php esc_html_e('Wordt als niet-geverifieerd toegevoegd — de daadwerkelijke inlogmethode (Google, Microsoft, of e-maillink) wordt vastgesteld zodra het lid er zelf mee inlogt.', 'avpvh-members'); ?></p>
                </td>
            </tr>
        </table>
        <?php submit_button(__('Koppelen', 'avpvh-members'), 'secondary'); ?>
    </form>
    </details>

    <details class="avpvh-detail-section" name="avpvh-detail-section">
    <summary><h2><?php esc_html_e('Kenmerken', 'avpvh-members'); ?></h2></summary>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('avpvh_save_member_flags'); ?>
        <input type="hidden" name="action" value="avpvh_save_member_flags">
        <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
        <?php if (!$all_flags) : ?>
            <p class="description"><?php esc_html_e('Nog geen kenmerken aangemaakt.', 'avpvh-members'); ?></p>
        <?php else : ?>
            <ul style="margin:0 0 1em">
                <?php foreach ($all_flags as $flag) : ?>
                    <li>
                        <label>
                            <input type="checkbox" name="flag_ids[]" value="<?php echo esc_attr($flag->id); ?>"
                                <?php checked(in_array((int) $flag->id, $member_flag_ids, true)); ?>>
                            <?php echo esc_html($flag->label); ?>
                            <?php if ($flag->affects_fees) : ?>
                                <span title="<?php echo esc_attr__('Vrijgesteld van contributie', 'avpvh-members'); ?>" style="color:#787c82">(<?php esc_html_e('vrijgesteld van contributie', 'avpvh-members'); ?>)</span>
                            <?php endif; ?>
                            <?php if ($flag->sets_inactive) : ?>
                                <span title="<?php echo esc_attr__('Zet status automatisch op inactief', 'avpvh-members'); ?>" style="color:#b32d2e">(<?php esc_html_e('zet op inactief', 'avpvh-members'); ?>)</span>
                            <?php endif; ?>
                        </label>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php submit_button(__('Kenmerken opslaan', 'avpvh-members'), 'secondary'); ?>
    </form>
    <p class="description">
        <?php printf(/* translators: %s: link to the settings page */ esc_html__('Nieuw kenmerk nodig? %s bij Instellingen.', 'avpvh-members'), '<a href="' . esc_url(add_query_arg(['page' => 'avpvh-settings'], admin_url('admin.php'))) . '">' . esc_html__('Beheer de lijst met kenmerken', 'avpvh-members') . '</a>'); ?>
    </p>
    </details>

    <?php
    $alias_type_labels = [
        'maiden'       => __('Geboortenaam', 'avpvh-members'),
        'married'      => __('Getrouwde naam', 'avpvh-members'),
        'nickname'     => __('Roepnaam', 'avpvh-members'),
        'spelling'     => __('Spellingvariant', 'avpvh-members'),
        'abbreviation' => __('Afkorting', 'avpvh-members'),
        'historical'   => __('Historische naam', 'avpvh-members'),
    ];
    ?>
    <details id="avpvh-name-aliases" class="avpvh-detail-section" name="avpvh-detail-section"<?php echo $alias_notice ? ' open' : ''; ?>>
    <summary><h2><?php esc_html_e('Naamvarianten', 'avpvh-members'); ?></h2></summary>
    <p class="description"><?php esc_html_e('Andere namen waaronder dit lid bekend is of was (meisjesnaam, oude spelling, afkorting). Imports, de dubbelcheck bij Nieuw lid en het zoeken in Ledenbeheer vinden het lid ook onder deze namen. Leg alleen varianten vast die zeker bij dit lid horen.', 'avpvh-members'); ?></p>
    <div style="overflow-x:auto">
    <table class="wp-list-table widefat striped">
        <thead><tr><th><?php esc_html_e('Naam', 'avpvh-members'); ?></th><th><?php esc_html_e('Soort', 'avpvh-members'); ?></th><th><?php esc_html_e('Van', 'avpvh-members'); ?></th><th><?php esc_html_e('Tot', 'avpvh-members'); ?></th><th><?php esc_html_e('Herkomst', 'avpvh-members'); ?></th><th><?php esc_html_e('Notitie', 'avpvh-members'); ?></th><th></th></tr></thead>
        <tbody>
        <?php if (!$name_aliases) : ?>
            <tr><td colspan="7"><?php esc_html_e('Nog geen naamvarianten vastgelegd.', 'avpvh-members'); ?></td></tr>
        <?php else : foreach ($name_aliases as $alias) : ?>
            <tr>
                <td>
                    <?php echo esc_html(avpvh_format_name($alias)); ?>
                    <?php if ($alias->conflicts) : ?>
                        <br><span style="color:#b32d2e"><?php esc_html_e('Ook de naam van:', 'avpvh-members'); ?>
                        <?php foreach ($alias->conflicts as $i => $other_id) :
                            $other = AVPVH_DB::get_member((int) $other_id); ?>
                            <?php echo $i ? ', ' : ''; ?><a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-member-detail', 'id' => (int) $other_id], admin_url('admin.php'))); ?>"><?php echo esc_html($other ? avpvh_format_name($other) : '#' . $other_id); ?></a>
                        <?php endforeach; ?>
                        — <?php esc_html_e('imports koppelen deze naam daarom niet automatisch.', 'avpvh-members'); ?></span>
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html($alias_type_labels[$alias->alias_type] ?? $alias->alias_type); ?></td>
                <td><?php echo esc_html($alias->valid_from ?: '—'); ?></td>
                <td><?php echo esc_html($alias->valid_until ?: '—'); ?></td>
                <td><?php echo esc_html($alias->source); ?></td>
                <td><?php echo esc_html($alias->note); ?></td>
                <td>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                        <?php wp_nonce_field('avpvh_delete_name_alias'); ?>
                        <input type="hidden" name="action" value="avpvh_delete_name_alias">
                        <input type="hidden" name="id" value="<?php echo esc_attr($alias->id); ?>">
                        <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                        <button type="submit" class="button button-small" data-avpvh-confirm="<?php echo esc_attr(__('Deze naamvariant verwijderen?', 'avpvh-members')); ?>"><?php esc_html_e('Verwijderen', 'avpvh-members'); ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
    </div>

    <h3><?php esc_html_e('Naamvariant toevoegen', 'avpvh-members'); ?></h3>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('avpvh_save_name_alias'); ?>
        <input type="hidden" name="action" value="avpvh_save_name_alias">
        <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e('Naam', 'avpvh-members'); ?></th>
                <td>
                    <label class="screen-reader-text" for="avpvh-new-first-name"><?php esc_html_e('Voornaam', 'avpvh-members'); ?></label>
                    <input type="text" id="avpvh-new-first-name" name="first_name" placeholder="<?php esc_attr_e('Voornaam', 'avpvh-members'); ?>" required>
                    <label class="screen-reader-text" for="avpvh-new-suffix"><?php esc_html_e('Tussenvoegsel', 'avpvh-members'); ?></label>
                    <input type="text" id="avpvh-new-suffix" name="suffix" placeholder="<?php esc_attr_e('Tussenvoegsel', 'avpvh-members'); ?>" style="width:8em">
                    <label class="screen-reader-text" for="avpvh-new-last-name"><?php esc_html_e('Achternaam', 'avpvh-members'); ?></label>
                    <input type="text" id="avpvh-new-last-name" name="last_name" placeholder="<?php esc_attr_e('Achternaam', 'avpvh-members'); ?>" required>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="alias_type"><?php esc_html_e('Soort', 'avpvh-members'); ?></label></th>
                <td>
                    <select id="alias_type" name="alias_type">
                        <?php foreach ($alias_type_labels as $type => $label) : ?>
                            <option value="<?php echo esc_attr($type); ?>"<?php selected($type, 'maiden'); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?php esc_html_e('van', 'avpvh-members'); ?> <input type="date" name="valid_from"></label>
                    <label><?php esc_html_e('tot', 'avpvh-members'); ?> <input type="date" name="valid_until"></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="alias_source"><?php esc_html_e('Herkomst', 'avpvh-members'); ?></label></th>
                <td><input type="text" id="alias_source" name="source" class="regular-text" maxlength="100" placeholder="<?php esc_attr_e('bijv. ledenlijst 1985, mail van het lid', 'avpvh-members'); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="alias_note"><?php esc_html_e('Notitie', 'avpvh-members'); ?></label></th>
                <td><input type="text" id="alias_note" name="note" class="large-text" maxlength="255"></td>
            </tr>
        </table>
        <?php submit_button(__('Naamvariant toevoegen', 'avpvh-members'), 'secondary'); ?>
    </form>
    </details>

    <details class="avpvh-detail-section" name="avpvh-detail-section" id="avpvh-address-history"<?php echo $address_section_open ? ' open' : ''; ?>>
    <summary><h2><?php echo $may_see_history ? esc_html__('Adreshistorie', 'avpvh-members') : esc_html__('Adres', 'avpvh-members'); ?></h2></summary>
    <?php if ($hidden_old_addresses) : ?>
        <p class="description"><?php echo esc_html(sprintf(/* translators: %d: number of addresses */ _n('%d oud adres is alleen zichtbaar voor wie oude adressen mag zien (Paginarechten).', '%d oude adressen zijn alleen zichtbaar voor wie oude adressen mag zien (Paginarechten).', $hidden_old_addresses, 'avpvh-members'), $hidden_old_addresses)); ?></p>
    <?php endif; ?>
    <?php if ($current_address_count > 1) : ?>
        <div class="notice notice-warning inline"><p><?php echo esc_html(sprintf(/* translators: %d: number of addresses */ __('Dit lid heeft %d adressen die vandaag allemaal geldig zijn. Zet bij de oude een einddatum of verwijder dubbele rijen.', 'avpvh-members'), $current_address_count)); ?></p></div>
    <?php endif; ?>
    <p class="description"><?php esc_html_e('Een nieuw adres via het profiel sluit de vorige rij af en voegt een nieuwe toe; opnieuw opslaan van hetzelfde adres voegt niets toe. Hier kun je de geldigheidsdatums van een rij corrigeren of een foutieve/dubbele rij verwijderen.', 'avpvh-members'); ?></p>
    <p class="description"><?php esc_html_e('Een adres dat een lid zelf invoert, geeft pas huishoudrechten (gegevens van huisgenoten zien en bewerken) als je het hier bevestigt.', 'avpvh-members'); ?></p>
    <p class="description"><?php esc_html_e('Markeer bekende fouten met “Adres onjuist” en leg eventueel uit wat er fout is. De oorspronkelijke gegevens blijven bewaard. Een gemarkeerd adres wordt niet in de ledenlijst gebruikt en geeft geen huishoudrechten. Niet gemarkeerd betekent niet dat het adres is gecontroleerd.', 'avpvh-members'); ?></p>
    <div style="overflow-x:auto">
    <table class="wp-list-table widefat striped">
        <thead><tr><th><?php esc_html_e('Straat', 'avpvh-members'); ?></th><th><?php esc_html_e('Nr', 'avpvh-members'); ?></th><th><?php esc_html_e('Postcode', 'avpvh-members'); ?></th><th><?php esc_html_e('Stad', 'avpvh-members'); ?></th><th><?php esc_html_e('Land', 'avpvh-members'); ?></th><th><?php esc_html_e('Van', 'avpvh-members'); ?></th><th><?php esc_html_e('Tot', 'avpvh-members'); ?></th><th><?php esc_html_e('Adreskwaliteit', 'avpvh-members'); ?></th><th></th></tr></thead>
        <tbody>
        <?php if (!$addresses) : ?>
            <tr><td colspan="9"><?php esc_html_e('Geen adressen.', 'avpvh-members'); ?></td></tr>
        <?php else : foreach ($addresses as $a) : ?>
            <?php $address_form = 'avpvh-address-edit-' . (int) $a->id; ?>
            <tr>
                <td><?php echo esc_html($a->street); ?></td>
                <td><?php echo esc_html(AVPVH_Address_Normalizer::format_house_number((string) $a->house_number, (string) $a->house_number_addition)); ?></td>
                <td><?php echo esc_html($a->postal_code); ?></td>
                <td><?php echo esc_html($a->city); ?></td>
                <td><?php echo esc_html($a->country); ?></td>
                <td><label class="screen-reader-text" for="avpvh-address-from-<?php echo esc_attr($a->id); ?>"><?php esc_html_e('Geldig vanaf', 'avpvh-members'); ?></label><input type="date" id="avpvh-address-from-<?php echo esc_attr($a->id); ?>" name="valid_from" form="<?php echo esc_attr($address_form); ?>" value="<?php echo esc_attr($a->valid_from); ?>" style="width:9.5em"></td>
                <td><label class="screen-reader-text" for="avpvh-address-until-<?php echo esc_attr($a->id); ?>"><?php esc_html_e('Geldig tot', 'avpvh-members'); ?></label><input type="date" id="avpvh-address-until-<?php echo esc_attr($a->id); ?>" name="valid_until" form="<?php echo esc_attr($address_form); ?>" value="<?php echo esc_attr($a->valid_until); ?>" style="width:9.5em">
                    <?php echo AVPVH_Address_Cleanup::outdated_badge($a, (string) $member->status); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?></td>
                <td>
                    <label><input type="checkbox" name="is_incorrect" value="1" form="<?php echo esc_attr($address_form); ?>" <?php checked(!empty($a->is_incorrect)); ?>> <?php esc_html_e('Adres onjuist', 'avpvh-members'); ?></label>
                    <label class="screen-reader-text" for="avpvh-address-reason-<?php echo esc_attr($a->id); ?>"><?php esc_html_e('Wat is er onjuist?', 'avpvh-members'); ?></label>
                    <input type="text" id="avpvh-address-reason-<?php echo esc_attr($a->id); ?>" name="incorrect_reason" form="<?php echo esc_attr($address_form); ?>" maxlength="255" value="<?php echo esc_attr($a->incorrect_reason ?? ''); ?>" placeholder="<?php esc_attr_e('Toelichting (optioneel)', 'avpvh-members'); ?>">
                </td>
                <td>
                <form id="<?php echo esc_attr($address_form); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                    <?php wp_nonce_field('avpvh_update_address'); ?>
                    <input type="hidden" name="action" value="avpvh_update_address">
                    <input type="hidden" name="id" value="<?php echo esc_attr($a->id); ?>">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                    <input type="hidden" name="address_quality_present" value="1">
                        <button type="submit" class="button button-small"><?php esc_html_e('Opslaan', 'avpvh-members'); ?></button>
                </form>
                <?php if (!empty($a->member_entered) && empty($a->is_incorrect)) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                    <?php wp_nonce_field('avpvh_confirm_address'); ?>
                    <input type="hidden" name="action" value="avpvh_confirm_address">
                    <input type="hidden" name="id" value="<?php echo esc_attr($a->id); ?>">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                    <button type="submit" class="button button-small button-primary" title="<?php echo esc_attr__('Door het lid zelf ingevoerd; bevestigen geeft huishoudrechten', 'avpvh-members'); ?>"><?php esc_html_e('Bevestigen', 'avpvh-members'); ?></button>
                </form>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                    <?php wp_nonce_field('avpvh_delete_address'); ?>
                    <input type="hidden" name="action" value="avpvh_delete_address">
                    <input type="hidden" name="id" value="<?php echo esc_attr($a->id); ?>">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                    <button type="submit" class="button button-small" data-avpvh-confirm="<?php echo esc_attr(__('Dit adres verwijderen?', 'avpvh-members')); ?>"><?php esc_html_e('Verwijderen', 'avpvh-members'); ?></button>
                </form>
                    </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
    </div>
    </details>

    <details class="avpvh-detail-section" name="avpvh-detail-section">
    <summary><h2><?php esc_html_e('Groepen (toegangsrechten)', 'avpvh-members'); ?></h2></summary>
    <p class="description"><?php esc_html_e('Groepslidmaatschap regelt echte toegang (bijv. secretaris-rechten, de boek-groep voor "Zoeken in documenten") — los van de kenmerken hierboven, die alleen labels/filters zijn. De groepen leden en ex-leden volgen de status hierboven.', 'avpvh-members'); ?></p>
    <?php
    $can_manage_groups = current_user_can('manage_options');
    $all_groups     = AVPVH_Directory::list_groups();
    $current_groups = AVPVH_Directory::get_user_groups($member->lldap_user_id);
    if (!is_wp_error($all_groups)) {
        $all_groups = AVPVH_Directory::only_pvh_groups($all_groups);
    }
    ?>
    <?php if (is_wp_error($all_groups) || is_wp_error($current_groups)) : ?>
        <p class="description"><?php esc_html_e('Kon de groepen niet ophalen.', 'avpvh-members'); ?></p>
    <?php else : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('avpvh_save_groups'); ?>
            <input type="hidden" name="action" value="avpvh_save_groups">
            <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
            <fieldset <?php disabled(!$can_manage_groups); ?>>
            <p>
                <?php foreach ($all_groups as $group) : ?>
                    <?php AVPVH_Member_Status::render_group_checkbox($group, $current_groups); ?>
                <?php endforeach; ?>
                <?php if (!$all_groups) : ?>
                    <em><?php esc_html_e('Geen groepen gevonden.', 'avpvh-members'); ?></em>
                <?php endif; ?>
            </p>
            </fieldset>
            <?php if ($can_manage_groups) : ?>
                <?php submit_button(__('Groepen opslaan', 'avpvh-members'), 'secondary'); ?>
            <?php else : ?>
                <p class="description"><?php esc_html_e('Alleen een beheerder kan toegangsrechten wijzigen.', 'avpvh-members'); ?></p>
            <?php endif; ?>
        </form>
    <?php endif; ?>
    </details>

    <?php elseif ($active_tab === 'activities') : ?>
    <h2><?php esc_html_e('Deelname', 'avpvh-members'); ?></h2>
    <div style="overflow-x:auto">
    <table class="wp-list-table widefat striped">
        <thead><tr><th><?php esc_html_e('Activiteit', 'avpvh-members'); ?></th><th><?php esc_html_e('Jaar', 'avpvh-members'); ?></th><th><?php esc_html_e('Locatie/kenmerk', 'avpvh-members'); ?></th><th><?php esc_html_e('Nachten', 'avpvh-members'); ?></th><th><?php esc_html_e('Nawacht', 'avpvh-members'); ?></th><th><?php esc_html_e('Dieet', 'avpvh-members'); ?></th><th><?php esc_html_e('Notities', 'avpvh-members'); ?></th></tr></thead>
        <tbody>
        <?php if (!$activities) : ?>
            <tr><td colspan="7"><?php esc_html_e('Geen activiteiten.', 'avpvh-members'); ?></td></tr>
        <?php else : foreach ($activities as $c) : ?>
            <tr>
                <td><?php echo esc_html($c->name); ?></td>
                <td><?php echo esc_html($c->year); ?></td>
                <td><?php echo esc_html($c->kenmerk); ?></td>
                <td><?php echo esc_html($c->nights ?? '—'); ?></td>
                <td><?php echo $c->nawacht ? esc_html__('Ja', 'avpvh-members') : esc_html__('Nee', 'avpvh-members'); ?></td>
                <td><?php echo esc_html($c->diet ?: '—'); ?></td>
                <td><?php echo esc_html($c->notes ?: '—'); ?></td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
    </div>

    <?php elseif ($active_tab === 'fees') : ?>
    <?php AVPVH_Fees_Admin::render_member_tab($member_id); ?>

    <?php elseif ($active_tab === 'relationships') : ?>
    <?php AVPVH_Member_Profile_Sections::render_relationships($member); ?>
    <?php endif; ?>
</div>
