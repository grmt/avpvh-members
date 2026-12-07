<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- single-execution admin template (AVPVH_Mailings_Admin::render()); its variables are function-local in practice
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the query string only picks the view, the list to show (rights checked by require_list()), a name search and notices; nothing is changed

$view = sanitize_key(wp_unslash($_GET['view'] ?? ''));
$manager = AVPVH_Mailing_List_Rights::current_user_is_manager();
$known_groups = AVPVH_Mailing_Lists_Admin::known_groups();
$kind_labels = [
    'newsletter' => __('Nieuwsbrief (alleen wie de nieuwsbrief heeft aangevinkt)', 'avpvh-members'),
    'practical'  => __('Praktisch (geen aanmelding nodig)', 'avpvh-members'),
];
$post_url = admin_url('admin-post.php');
$group_boxes = static function (string $name, array $checked) use ($known_groups): void {
    foreach ($known_groups as $group) {
        printf(
            '<label style="display:inline-block;margin:0 12px 4px 0;"><input type="checkbox" name="%1$s[]" value="%2$s"%3$s> %2$s</label>',
            esc_attr($name),
            esc_attr($group),
            checked(in_array($group, $checked, true), true, false)
        );
    }
};
$status_boxes = static function (array $checked): void {
    foreach (AVPVH_Mailing_Lists::STATUSES as $status) {
        printf(
            '<label style="display:inline-block;margin:0 12px 4px 0;"><input type="checkbox" name="statuses[]" value="%1$s"%2$s> %3$s</label>',
            esc_attr($status),
            checked(in_array($status, $checked, true), true, false),
            esc_html(AVPVH_Roles::STATUS_LABELS[$status] ?? $status)
        );
    }
};
$hidden = static function (string $action, int $id, array $extra = []): void {
    wp_nonce_field($action);
    echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
    echo '<input type="hidden" name="id" value="' . (int) $id . '">';
    foreach ($extra as $name => $value) {
        echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
    }
};
$sender_rows = static function (object $list): void {
    $reply = (string) ($list->reply_to ?? '');
    $mode = $reply === AVPVH_Mailing_Lists::NOREPLY ? 'noreply' : ($reply === '' ? 'default' : 'address');
    ?>
    <tr><th scope="row"><label for="avpvh-from-name-<?php echo (int) $list->id; ?>"><?php esc_html_e('Afzendernaam', 'avpvh-members'); ?></label></th>
        <td><input type="text" id="avpvh-from-name-<?php echo (int) $list->id; ?>" name="from_name" class="regular-text" maxlength="100" value="<?php echo esc_attr((string) ($list->from_name ?? '')); ?>" placeholder="<?php echo esc_attr(AVPVH_Mailing_Mail::DEFAULT_FROM_NAME); ?>">
            <p class="description"><?php esc_html_e('Leeg: de standaardnaam.', 'avpvh-members'); ?></p></td></tr>
    <tr><th scope="row"><label for="avpvh-from-email-<?php echo (int) $list->id; ?>"><?php esc_html_e('Verzendadres', 'avpvh-members'); ?></label></th><td>
        <select id="avpvh-from-email-<?php echo (int) $list->id; ?>" name="from_email">
            <option value=""><?php esc_html_e('automatisch: het antwoordadres als de site daarvandaan kan versturen, anders het standaardadres', 'avpvh-members'); ?></option>
            <?php foreach (AVPVH_Mailing_Mail::choosable_sender_addresses((string) ($list->from_email ?? '')) as $address) : ?>
                <option value="<?php echo esc_attr($address); ?>" <?php selected(strtolower((string) ($list->from_email ?? '')), $address); ?>><?php echo esc_html($address); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php esc_html_e('Alleen adressen waarvoor FluentSMTP een verbinding heeft. Een nieuw adres voeg je toe in Google (Send mail as) en in FluentSMTP.', 'avpvh-members'); ?></p>
    </td></tr>
    <tr><th scope="row"><?php esc_html_e('Antwoorden naar', 'avpvh-members'); ?></th><td>
        <label style="display:block;"><input type="radio" name="reply_mode" value="default" <?php checked($mode, 'default'); ?>> <?php
            /* translators: %s: default reply address */
            echo esc_html(sprintf(__('standaard (%s)', 'avpvh-members'), AVPVH_Mailing_Mail::DEFAULT_REPLY_TO));
        ?></label>
        <label style="display:block;"><input type="radio" name="reply_mode" value="address" <?php checked($mode, 'address'); ?>> <?php esc_html_e('dit adres:', 'avpvh-members'); ?>
            <input type="email" name="reply_to" class="regular-text" value="<?php echo esc_attr($mode === 'address' ? $reply : ''); ?>" aria-label="<?php esc_attr_e('Antwoordadres', 'avpvh-members'); ?>"></label>
        <label style="display:block;"><input type="radio" name="reply_mode" value="noreply" <?php checked($mode, 'noreply'); ?>> <?php
            /* translators: %s: no-reply address */
            echo esc_html(sprintf(__('geen antwoorden (%s; de e-mail zegt dat antwoorden niet gelezen worden)', 'avpvh-members'), AVPVH_Mailing_Mail::NOREPLY_ADDRESS));
        ?></label>
    </td></tr>
    <tr><th scope="row"><?php esc_html_e('Kopie naar de groep', 'avpvh-members'); ?></th><td>
        <input type="hidden" name="group_copy" value="0">
        <label><input type="checkbox" name="group_copy" value="1" <?php checked((int) ($list->group_copy ?? 1), 1); ?>> <?php esc_html_e('Stuur per mailing één kopie naar het antwoordadres (bij geen antwoorden: naar het standaardadres), zodat die mailbox laat zien wat er is verstuurd.', 'avpvh-members'); ?></label>
    </td></tr>
    <?php
};
$notices = [
    'list_saved'     => __('Verzendlijst opgeslagen.', 'avpvh-members'),
    'list_deleted'   => __('Verzendlijst verwijderd.', 'avpvh-members'),
    'source_added'   => __('Bron toegevoegd.', 'avpvh-members'),
    'source_removed' => __('Bron verwijderd.', 'avpvh-members'),
    'excluded'       => __('Persoon uitgesloten van deze lijst.', 'avpvh-members'),
    'included'       => __('Uitsluiting opgeheven.', 'avpvh-members'),
    'admin_senders_saved' => __('Verzendadressen voor beheerders opgeslagen.', 'avpvh-members'),
];
$list_errors = [
    'name'     => __('Geef de verzendlijst een naam.', 'avpvh-members'),
    'reply_to' => __('Antwoorden naar: vul een geldig e-mailadres in.', 'avpvh-members'),
    'from_email' => __('Verzendadres: kies een adres waarvoor de site een verbinding heeft.', 'avpvh-members'),
    'source' => __('Die bron kon niet worden toegevoegd (leeg, onbekend of staat er al).', 'avpvh-members'),
];
?>
<div class="wrap avpvh-mailing-lists">
    <h1 class="wp-heading-inline"><?php esc_html_e('Verzendlijsten', 'avpvh-members'); ?></h1>
    <a href="<?php echo esc_url(AVPVH_Mailings_Admin::url()); ?>" class="page-title-action"><?php esc_html_e('Terug naar Mailings', 'avpvh-members'); ?></a>
    <hr class="wp-header-end">

    <?php foreach ($notices as $key => $text) : ?>
        <?php if (!empty($_GET[$key])) : ?>
            <div class="notice notice-success is-dismissible"><p><?php echo esc_html($text); ?></p></div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!empty($_GET['list_error']) && isset($list_errors[$_GET['list_error']])) : ?>
        <div class="notice notice-error"><p><?php echo esc_html($list_errors[sanitize_key(wp_unslash($_GET['list_error']))]); ?></p></div>
    <?php endif; ?>

<?php if ($view === 'list') :
    $list = AVPVH_Mailing_Lists_Admin::require_list(absint($_GET['id'] ?? 0), 'send');
    $own = $list->rights['own'];
    $resolved = AVPVH_Mailing_Lists::resolve($list);
    $exclusions = AVPVH_Mailing_Lists::get_exclusions($list->id);
    $skip_labels = AVPVH_Mailing_Lists::skip_labels();
    ?>
    <h2><?php echo esc_html($list->name); ?></h2>
    <p>
        <?php echo esc_html($kind_labels[$list->kind] ?? $list->kind); ?>.
        <?php esc_html_e('Eigenaars:', 'avpvh-members'); ?> <?php echo esc_html($list->owner_groups ? implode(', ', $list->owner_groups) : __('alleen het bestuur', 'avpvh-members')); ?>.
        <?php esc_html_e('Mag versturen:', 'avpvh-members'); ?> <?php echo esc_html($list->sender_groups ? implode(', ', $list->sender_groups) : '—'); ?>.
        <?php esc_html_e('Afzender:', 'avpvh-members'); ?> <?php
            $from_email = AVPVH_Mailing_Mail::from_email([$list]);
            echo esc_html(AVPVH_Mailing_Mail::from_name([$list]) . ' <' . ($from_email !== '' ? $from_email : __('standaardadres van de site', 'avpvh-members')) . '>');
        ?>,
        <?php esc_html_e('antwoorden naar', 'avpvh-members'); ?> <?php echo esc_html(AVPVH_Mailing_Mail::reply_to([$list])); ?><?php
        $copy_to = AVPVH_Mailing_Mail::copy_addresses([$list]);
        echo esc_html($copy_to ? ', ' . __('kopie naar', 'avpvh-members') . ' ' . implode(', ', $copy_to) : ', ' . __('geen kopie', 'avpvh-members')); ?>.
        <?php if ($list->statuses) : ?>
            <?php esc_html_e('Alleen:', 'avpvh-members'); ?> <?php echo esc_html(implode(', ', array_map(static fn($s) => AVPVH_Roles::STATUS_LABELS[$s] ?? $s, $list->statuses))); ?>.
        <?php endif; ?>
    </p>
    <?php if ($list->description !== '') : ?><p class="description"><?php echo esc_html($list->description); ?></p><?php endif; ?>

    <?php if ($own) : ?>
        <details>
            <summary><strong><?php esc_html_e('Instellingen wijzigen', 'avpvh-members'); ?></strong></summary>
            <form method="post" action="<?php echo esc_url($post_url); ?>">
                <?php $hidden('avpvh_mailing_list_save', $list->id); ?>
                <table class="form-table">
                    <?php if ($manager) : ?>
                        <tr><th scope="row"><label for="avpvh-list-name"><?php esc_html_e('Naam', 'avpvh-members'); ?></label></th>
                            <td><input type="text" id="avpvh-list-name" name="name" class="regular-text" maxlength="100" value="<?php echo esc_attr($list->name); ?>"></td></tr>
                    <?php endif; ?>
                    <tr><th scope="row"><label for="avpvh-list-description"><?php esc_html_e('Omschrijving', 'avpvh-members'); ?></label></th>
                        <td><input type="text" id="avpvh-list-description" name="description" class="large-text" maxlength="255" value="<?php echo esc_attr($list->description); ?>"></td></tr>
                    <?php if ($manager) : ?>
                        <tr><th scope="row"><?php esc_html_e('Soort', 'avpvh-members'); ?></th><td>
                            <?php foreach ($kind_labels as $kind => $label) : ?>
                                <label style="display:block;"><input type="radio" name="kind" value="<?php echo esc_attr($kind); ?>" <?php checked($list->kind, $kind); ?>> <?php echo esc_html($label); ?></label>
                            <?php endforeach; ?>
                        </td></tr>
                        <tr><th scope="row"><?php esc_html_e('Eigenaars (mogen de lijst wijzigen)', 'avpvh-members'); ?></th><td><?php $group_boxes('owner_groups', $list->owner_groups); ?></td></tr>
                    <?php endif; ?>
                    <tr><th scope="row"><?php esc_html_e('Mogen versturen', 'avpvh-members'); ?></th><td><?php $group_boxes('sender_groups', $list->sender_groups); ?></td></tr>
                    <?php $sender_rows($list); ?>
                    <?php if ($manager) : ?>
                        <tr><th scope="row"><?php esc_html_e('Alleen met status', 'avpvh-members'); ?></th><td>
                            <?php $status_boxes($list->statuses); ?>
                            <p class="description"><?php esc_html_e('Niets aangevinkt: iedere status.', 'avpvh-members'); ?></p>
                        </td></tr>
                    <?php endif; ?>
                </table>
                <?php if (!$manager) : ?>
                    <input type="hidden" name="name" value="<?php echo esc_attr($list->name); ?>">
                <?php endif; ?>
                <?php submit_button(__('Opslaan', 'avpvh-members'), 'primary', 'submit', false); ?>
            </form>
            <?php if ($manager) : ?>
                <form method="post" action="<?php echo esc_url($post_url); ?>" style="margin-top:8px;" data-avpvh-confirm="<?php esc_attr_e('Deze verzendlijst verwijderen? Verzonden mailings blijven bewaard.', 'avpvh-members'); ?>">
                    <?php $hidden('avpvh_mailing_list_delete', $list->id); ?>
                    <button type="submit" class="button button-link-delete"><?php esc_html_e('Verzendlijst verwijderen', 'avpvh-members'); ?></button>
                </form>
            <?php endif; ?>
        </details>
    <?php endif; ?>

    <h3><?php esc_html_e('Wie staat erop', 'avpvh-members'); ?></h3>
    <p class="description"><?php esc_html_e('Iedereen uit de bronnen hieronder, één keer. Mensen komen alleen uit de ledenadministratie: wie er niet in staat, voeg je eerst toe via Nieuwe persoon.', 'avpvh-members'); ?></p>
    <table class="widefat striped">
        <thead><tr><th><?php esc_html_e('Bron', 'avpvh-members'); ?></th><?php if ($own) : ?><th></th><?php endif; ?></tr></thead>
        <tbody>
        <?php $sources = AVPVH_Mailing_Lists::get_sources($list->id); ?>
        <?php if (!$sources) : ?>
            <tr><td colspan="2"><em><?php esc_html_e('Nog geen bronnen.', 'avpvh-members'); ?></em></td></tr>
        <?php endif; ?>
        <?php foreach ($sources as $source) : ?>
            <tr>
                <td><?php echo esc_html(AVPVH_Mailing_List_Sources::label($source)); ?></td>
                <?php if ($own) : ?>
                    <td style="text-align:right;">
                        <form method="post" action="<?php echo esc_url($post_url); ?>">
                            <?php $hidden('avpvh_mailing_list_unsource', $list->id, ['source_id' => (int) $source->id]); ?>
                            <button type="submit" class="button-link button-link-delete"><?php esc_html_e('Verwijderen', 'avpvh-members'); ?></button>
                        </form>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($own) : ?>
        <form method="post" action="<?php echo esc_url($post_url); ?>" style="margin:12px 0;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <?php $hidden('avpvh_mailing_list_source', $list->id); ?>
            <label for="avpvh-source-type"><?php esc_html_e('Bron toevoegen:', 'avpvh-members'); ?></label>
            <select name="source_type" id="avpvh-source-type">
                <option value="group"><?php esc_html_e('Groep', 'avpvh-members'); ?></option>
                <option value="flag"><?php esc_html_e('Kenmerk', 'avpvh-members'); ?></option>
                <option value="status"><?php esc_html_e('Status', 'avpvh-members'); ?></option>
                <option value="activity"><?php esc_html_e('Activiteit', 'avpvh-members'); ?></option>
                <?php if (AVPVH_Mailing_List_Sources::book_orders_available()) : ?>
                    <option value="book_order"><?php esc_html_e('Boekbestelling', 'avpvh-members'); ?></option>
                <?php endif; ?>
            </select>
            <select name="source_value_group" aria-label="<?php esc_attr_e('Groep', 'avpvh-members'); ?>">
                <option value=""><?php esc_html_e('— groep —', 'avpvh-members'); ?></option>
                <?php foreach ($known_groups as $group) : ?><option value="<?php echo esc_attr($group); ?>"><?php echo esc_html($group); ?></option><?php endforeach; ?>
            </select>
            <select name="source_value_flag" aria-label="<?php esc_attr_e('Kenmerk', 'avpvh-members'); ?>">
                <option value=""><?php esc_html_e('— kenmerk —', 'avpvh-members'); ?></option>
                <?php foreach (AVPVH_DB::get_all_flags() as $flag) : ?><option value="<?php echo esc_attr($flag->slug); ?>"><?php echo esc_html($flag->label); ?></option><?php endforeach; ?>
            </select>
            <select name="source_value_status" aria-label="<?php esc_attr_e('Status', 'avpvh-members'); ?>">
                <option value=""><?php esc_html_e('— status —', 'avpvh-members'); ?></option>
                <?php foreach (AVPVH_Mailing_Lists::STATUSES as $status) : ?><option value="<?php echo esc_attr($status); ?>"><?php echo esc_html(AVPVH_Roles::STATUS_LABELS[$status] ?? $status); ?></option><?php endforeach; ?>
            </select>
            <select name="source_value_activity" aria-label="<?php esc_attr_e('Activiteit', 'avpvh-members'); ?>">
                <option value=""><?php esc_html_e('— activiteit —', 'avpvh-members'); ?></option>
                <?php foreach (array_reverse(AVPVH_DB::get_activities()) as $activity) : ?>
                    <option value="<?php echo (int) $activity->id; ?>"><?php echo esc_html(trim($activity->name . ' ' . substr((string) $activity->start_date, 0, 4))); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (AVPVH_Mailing_List_Sources::book_orders_available()) : ?>
                <select name="source_value_book_order" aria-label="<?php esc_attr_e('Boekbestelling', 'avpvh-members'); ?>">
                    <option value=""><?php esc_html_e('— boekbestelling —', 'avpvh-members'); ?></option>
                    <?php foreach (AVPVH_Mailing_List_Sources::book_choice_labels() as $choice => $label) : ?><option value="<?php echo esc_attr($choice); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="submit" class="button"><?php esc_html_e('Toevoegen', 'avpvh-members'); ?></button>
        </form>
        <p class="description"><?php esc_html_e('Kies het soort bron en daarnaast welke; alleen de keuze bij dat soort telt.', 'avpvh-members'); ?></p>

        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="margin:12px 0;">
            <input type="hidden" name="page" value="<?php echo esc_attr(AVPVH_Mailings_Admin::SLUG); ?>">
            <input type="hidden" name="view" value="list">
            <input type="hidden" name="id" value="<?php echo (int) $list->id; ?>">
            <label for="avpvh-person-search"><?php esc_html_e('Persoon toevoegen:', 'avpvh-members'); ?></label>
            <input type="search" id="avpvh-person-search" name="person_search" value="<?php echo esc_attr(sanitize_text_field(wp_unslash($_GET['person_search'] ?? ''))); ?>" placeholder="<?php esc_attr_e('naam', 'avpvh-members'); ?>">
            <button type="submit" class="button"><?php esc_html_e('Zoeken', 'avpvh-members'); ?></button>
        </form>
        <?php
        $search = sanitize_text_field(wp_unslash($_GET['person_search'] ?? ''));
        if (mb_strlen($search) >= 2) :
            $found = array_slice(AVPVH_DB::get_members(['search' => $search]), 0, 20);
            ?>
            <?php if (!$found) : ?>
                <p><em><?php esc_html_e('Niemand gevonden. Staat de persoon nog niet in de ledenadministratie? Voeg hem of haar dan eerst toe via Nieuwe persoon.', 'avpvh-members'); ?></em></p>
            <?php else : ?>
                <ul>
                    <?php foreach ($found as $person) : ?>
                        <li style="display:flex;gap:8px;align-items:center;">
                            <span><?php echo esc_html(avpvh_format_name($person) . ' (' . (AVPVH_Roles::STATUS_LABELS[$person->status] ?? $person->status) . ')'); ?></span>
                            <form method="post" action="<?php echo esc_url($post_url); ?>">
                                <?php $hidden('avpvh_mailing_list_source', $list->id, ['source_type' => 'member', 'source_value' => (int) $person->id]); ?>
                                <button type="submit" class="button button-small"><?php esc_html_e('Toevoegen', 'avpvh-members'); ?></button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <h3><?php
        /* translators: %s: number of people */
        echo esc_html(sprintf(_n('Ontvangers (%s)', 'Ontvangers (%s)', count($resolved['recipients']), 'avpvh-members'), number_format_i18n(count($resolved['recipients']))));
    ?></h3>
    <table class="widefat striped">
        <thead><tr>
            <th><?php esc_html_e('Naam', 'avpvh-members'); ?></th>
            <th><?php echo $own ? esc_html__('E-mailadres', 'avpvh-members') : esc_html__('Per e-mail bereikbaar', 'avpvh-members'); ?></th>
            <?php if ($own) : ?><th><?php esc_html_e('Uitsluiten', 'avpvh-members'); ?></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($resolved['recipients'] as $member) : ?>
            <tr>
                <td><?php echo esc_html(avpvh_format_name($member)); ?></td>
                <td><?php echo $own ? esc_html(AVPVH_Mailing_Lists::real_email((string) $member->email)) : esc_html__('ja', 'avpvh-members'); ?></td>
                <?php if ($own) : ?>
                    <td>
                        <form method="post" action="<?php echo esc_url($post_url); ?>" style="display:flex;gap:4px;">
                            <?php $hidden('avpvh_mailing_list_exclude', $list->id, ['member_id' => (int) $member->id]); ?>
                            <input type="text" name="reason" placeholder="<?php esc_attr_e('reden (optioneel)', 'avpvh-members'); ?>" aria-label="<?php esc_attr_e('Reden', 'avpvh-members'); ?>">
                            <button type="submit" class="button button-small"><?php esc_html_e('Uitsluiten', 'avpvh-members'); ?></button>
                        </form>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($resolved['skipped']) : ?>
        <h3><?php esc_html_e('Op de lijst, maar krijgt geen mail', 'avpvh-members'); ?></h3>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Naam', 'avpvh-members'); ?></th>
                <th><?php esc_html_e('Waarom niet', 'avpvh-members'); ?></th>
                <?php if ($own) : ?><th></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($resolved['skipped'] as $skip) :
                $member = $skip['member'];
                $exclusion = $exclusions[(int) $member->id] ?? null;
                ?>
                <tr>
                    <td><?php echo esc_html(avpvh_format_name($member)); ?></td>
                    <td><?php
                        $why = $skip_labels[$skip['reason']] ?? $skip['reason'];
                        if ($exclusion) {
                            $by = $exclusion->created_by ? get_userdata((int) $exclusion->created_by) : null;
                            $why .= ' ' . sprintf(
                                /* translators: 1: who, 2: date */
                                __('door %1$s op %2$s', 'avpvh-members'),
                                $by ? $by->display_name : '—',
                                mysql2date('j-n-Y', (string) $exclusion->created_at)
                            );
                            if ($exclusion->reason !== '') {
                                $why .= ': ' . $exclusion->reason;
                            }
                        }
                        echo esc_html($why);
                    ?></td>
                    <?php if ($own) : ?>
                        <td><?php if ($exclusion) : ?>
                            <form method="post" action="<?php echo esc_url($post_url); ?>">
                                <?php $hidden('avpvh_mailing_list_include', $list->id, ['member_id' => (int) $member->id]); ?>
                                <button type="submit" class="button button-small"><?php esc_html_e('Uitsluiting opheffen', 'avpvh-members'); ?></button>
                            </form>
                        <?php endif; ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

<?php else :
    $lists = $manager ? AVPVH_Mailing_Lists::get_lists() : AVPVH_Mailing_List_Rights::lists_for_current_user();
    ?>
    <p class="description"><?php esc_html_e('Een verzendlijst is een selectie uit de ledenadministratie. Het bestuur maakt lijsten aan; de eigenaars van een lijst wijzigen hem, wie mag versturen kan ernaar mailen en ziet wie erop staat.', 'avpvh-members'); ?></p>
    <table class="widefat striped">
        <thead><tr>
            <th><?php esc_html_e('Naam', 'avpvh-members'); ?></th>
            <th><?php esc_html_e('Soort', 'avpvh-members'); ?></th>
            <th><?php esc_html_e('Eigenaars', 'avpvh-members'); ?></th>
            <th><?php esc_html_e('Mag versturen', 'avpvh-members'); ?></th>
        </tr></thead>
        <tbody>
        <?php if (!$lists) : ?>
            <tr><td colspan="4"><em><?php esc_html_e('Nog geen verzendlijsten.', 'avpvh-members'); ?></em></td></tr>
        <?php endif; ?>
        <?php foreach ($lists as $list) : ?>
            <tr>
                <td><a href="<?php echo esc_url(AVPVH_Mailings_Admin::url(['view' => 'list', 'id' => $list->id])); ?>"><?php echo esc_html($list->name); ?></a></td>
                <td><?php echo $list->kind === 'newsletter' ? esc_html__('Nieuwsbrief', 'avpvh-members') : esc_html__('Praktisch', 'avpvh-members'); ?></td>
                <td><?php echo esc_html($list->owner_groups ? implode(', ', $list->owner_groups) : '—'); ?></td>
                <td><?php echo esc_html($list->sender_groups ? implode(', ', $list->sender_groups) : '—'); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($manager) : ?>
        <h2><?php esc_html_e('Nieuwe verzendlijst', 'avpvh-members'); ?></h2>
        <form method="post" action="<?php echo esc_url($post_url); ?>">
            <?php $hidden('avpvh_mailing_list_save', 0); ?>
            <table class="form-table">
                <tr><th scope="row"><label for="avpvh-new-list-name"><?php esc_html_e('Naam', 'avpvh-members'); ?></label></th>
                    <td><input type="text" id="avpvh-new-list-name" name="name" class="regular-text" maxlength="100" required></td></tr>
                <tr><th scope="row"><label for="avpvh-new-list-description"><?php esc_html_e('Omschrijving', 'avpvh-members'); ?></label></th>
                    <td><input type="text" id="avpvh-new-list-description" name="description" class="large-text" maxlength="255"></td></tr>
                <tr><th scope="row"><?php esc_html_e('Soort', 'avpvh-members'); ?></th><td>
                    <?php foreach ($kind_labels as $kind => $label) : ?>
                        <label style="display:block;"><input type="radio" name="kind" value="<?php echo esc_attr($kind); ?>" <?php checked($kind, 'practical'); ?>> <?php echo esc_html($label); ?></label>
                    <?php endforeach; ?>
                </td></tr>
                <tr><th scope="row"><?php esc_html_e('Eigenaars (mogen de lijst wijzigen)', 'avpvh-members'); ?></th><td><?php $group_boxes('owner_groups', ['bestuur']); ?></td></tr>
                <tr><th scope="row"><?php esc_html_e('Mogen versturen', 'avpvh-members'); ?></th><td><?php $group_boxes('sender_groups', ['bestuur']); ?></td></tr>
                <?php $sender_rows((object) ['id' => 0, 'from_name' => '', 'reply_to' => '']); ?>
                <tr><th scope="row"><?php esc_html_e('Alleen met status', 'avpvh-members'); ?></th><td>
                    <?php $status_boxes([]); ?>
                    <p class="description"><?php esc_html_e('Niets aangevinkt: iedere status.', 'avpvh-members'); ?></p>
                </td></tr>
            </table>
            <p class="description"><?php esc_html_e('Na het aanmaken voeg je de bronnen toe: groepen, kenmerken, activiteiten of losse personen.', 'avpvh-members'); ?></p>
            <?php submit_button(__('Verzendlijst aanmaken', 'avpvh-members')); ?>
        </form>
    <?php endif; ?>

    <?php $all_senders = AVPVH_Mailing_Mail::sender_addresses(); ?>
    <?php if ($all_senders && current_user_can('manage_options')) : ?>
        <h2><?php esc_html_e('Verzendadressen alleen voor beheerders', 'avpvh-members'); ?></h2>
        <form method="post" action="<?php echo esc_url($post_url); ?>">
            <?php $hidden('avpvh_mailing_admin_senders', 0); ?>
            <?php $admin_only = AVPVH_Mailing_Mail::admin_only_senders(); ?>
            <?php foreach ($all_senders as $address) : ?>
                <label style="display:block;"><input type="checkbox" name="admin_only[]" value="<?php echo esc_attr($address); ?>" <?php checked(in_array($address, $admin_only, true)); ?>> <?php echo esc_html($address); ?></label>
            <?php endforeach; ?>
            <p class="description"><?php esc_html_e('Aangevinkte adressen kunnen alleen beheerders als verzendadres van een mailing of verzendlijst kiezen. Een adres dat een beheerder al heeft gekozen, blijft staan als iemand anders die lijst of mailing wijzigt.', 'avpvh-members'); ?></p>
            <?php submit_button(__('Opslaan', 'avpvh-members'), 'secondary'); ?>
        </form>
    <?php endif; ?>
<?php endif; ?>
</div>
