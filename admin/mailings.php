<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- single-execution admin template (AVPVH_Mailings_Admin::render()); its variables are function-local in practice
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the query string only picks the view, the mailing to show (rights checked by require_mailing()) and notices; nothing is changed

$view = sanitize_key(wp_unslash($_GET['view'] ?? ''));
$manager = AVPVH_Mailing_List_Rights::current_user_is_manager();
$sendable_lists = AVPVH_Mailing_List_Rights::lists_for_current_user();
$sendable_ids = array_map(static fn(object $l): int => $l->id, $sendable_lists);
$status_labels = [
    'draft'   => __('Concept', 'avpvh-members'),
    'sending' => __('Wordt verzonden', 'avpvh-members'),
    'sent'    => __('Verzonden', 'avpvh-members'),
];
$errors = [
    'state'  => __('Deze mailing is al verzonden en kan niet meer worden gewijzigd.', 'avpvh-members'),
    'empty'  => __('Vul onderwerp en tekst in.', 'avpvh-members'),
    'nobody' => __('Deze mailing bereikt niemand: kies een verzendlijst met ontvangers.', 'avpvh-members'),
    'test'   => __('De testmail kon niet worden verstuurd (geen e-mailadres bekend of versturen mislukt).', 'avpvh-members'),
    'html'   => __('Kies een .html-bestand.', 'avpvh-members'),
];
$person_name = static fn(object $row): string => avpvh_format_name((object) [
    'first_name' => (string) ($row->first_name ?? ''), 'suffix' => (string) ($row->suffix ?? ''), 'last_name' => (string) ($row->last_name ?? ''),
]);
$user_name = static function ($user_id): string {
    $user = $user_id ? get_userdata((int) $user_id) : null;
    return $user ? $user->display_name : '—';
};
$list_names = static function (object $mailing): string {
    $names = array_map(static fn(object $l): string => $l->name, AVPVH_Mailings::lists_of($mailing));
    return $names ? implode(', ', $names) : '—';
};
?>
<div class="wrap avpvh-mailings">
    <h1 class="wp-heading-inline"><?php esc_html_e('Mailings', 'avpvh-members'); ?></h1>
    <a href="<?php echo esc_url(AVPVH_Mailings_Admin::url(['view' => 'edit'])); ?>" class="page-title-action"><?php esc_html_e('Nieuwe mailing', 'avpvh-members'); ?></a>
    <a href="<?php echo esc_url(AVPVH_Mailings_Admin::url(['view' => 'lists'])); ?>" class="page-title-action"><?php esc_html_e('Verzendlijsten', 'avpvh-members'); ?></a>
    <hr class="wp-header-end">

    <?php if (!empty($_GET['mailing_error']) && isset($errors[$_GET['mailing_error']])) : ?>
        <div class="notice notice-error"><p><?php echo esc_html($errors[sanitize_key(wp_unslash($_GET['mailing_error']))]); ?></p></div>
    <?php endif; ?>
    <?php if (!empty($_GET['mailing_saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Concept opgeslagen.', 'avpvh-members'); ?></p></div>
    <?php endif; ?>
    <?php if (!empty($_GET['test_sent'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php
            /* translators: %s: e-mail address */
            printf(esc_html__('Testmail verstuurd naar %s.', 'avpvh-members'), esc_html(AVPVH_Mailings_Admin::test_address()));
        ?></p></div>
    <?php endif; ?>
    <?php if (isset($_GET['queued'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php
            $queued = (int) $_GET['queued'];
            /* translators: %s: number of people */
            printf(esc_html(_n('Verzenden gestart naar %s persoon.', 'Verzenden gestart naar %s personen.', $queued, 'avpvh-members')), esc_html(number_format_i18n($queued)));
        ?></p></div>
    <?php endif; ?>
    <?php if (!empty($_GET['deleted'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Concept verwijderd.', 'avpvh-members'); ?></p></div>
    <?php endif; ?>

<?php if ($view === 'edit') :
    $id = absint($_GET['id'] ?? 0);
    $mailing = $id ? AVPVH_Mailings_Admin::require_mailing($id) : (object) [
        'id' => 0, 'subject' => '', 'body' => '', 'list_ids' => [], 'status' => 'draft',
        'from_name' => '', 'from_email' => '', 'reply_to' => '', 'cc_info' => 0,
    ];
    if ($mailing->status !== 'draft') : ?>
        <p><?php esc_html_e('Deze mailing is al verzonden en kan niet meer worden gewijzigd.', 'avpvh-members'); ?>
            <a href="<?php echo esc_url(AVPVH_Mailings_Admin::url(['view' => 'mailing', 'id' => $mailing->id])); ?>"><?php esc_html_e('Bekijk de mailing', 'avpvh-members'); ?></a></p>
    <?php elseif (!$sendable_lists) : ?>
        <p><?php esc_html_e('Er is nog geen verzendlijst waar je naar mag versturen.', 'avpvh-members'); ?></p>
    <?php else : ?>
        <h2><?php echo $mailing->id ? esc_html__('Concept bewerken', 'avpvh-members') : esc_html__('Nieuwe mailing', 'avpvh-members'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
            <?php wp_nonce_field('avpvh_mailing_save'); ?>
            <input type="hidden" name="action" value="avpvh_mailing_save">
            <input type="hidden" name="id" value="<?php echo (int) $mailing->id; ?>">
            <table class="form-table">
                <tr>
                    <th scope="row"><?php esc_html_e('Verzendlijsten', 'avpvh-members'); ?></th>
                    <td><fieldset>
                        <?php foreach ($sendable_lists as $list) : ?>
                            <label style="display:block;margin-bottom:4px;">
                                <input type="checkbox" name="list_ids[]" value="<?php echo (int) $list->id; ?>" <?php checked(in_array($list->id, $mailing->list_ids, true)); ?>>
                                <?php echo esc_html($list->name); ?>
                                <?php if ($list->kind === 'newsletter') : ?><em>(<?php esc_html_e('nieuwsbrief', 'avpvh-members'); ?>)</em><?php endif; ?>
                                <?php if ($list->description !== '') : ?><span class="description"> — <?php echo esc_html($list->description); ?></span><?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                        <p class="description"><?php esc_html_e('Wie op meer lijsten staat, krijgt de mailing één keer.', 'avpvh-members'); ?></p>
                    </fieldset></td>
                </tr>
                <tr>
                    <th scope="row"><label for="avpvh-mailing-subject"><?php esc_html_e('Onderwerp', 'avpvh-members'); ?></label></th>
                    <td><input type="text" id="avpvh-mailing-subject" name="subject" class="large-text" maxlength="255" value="<?php echo esc_attr($mailing->subject); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Tekst', 'avpvh-members'); ?></th>
                    <td><?php
                        wp_editor($mailing->body, 'avpvh-mailing-body', [
                            'textarea_name' => 'body',
                            'media_buttons' => false,
                            'textarea_rows' => 16,
                            'teeny'         => false,
                        ]);
                    ?></td>
                </tr>
                <tr>
                    <th scope="row"><label for="avpvh-mailing-html"><?php esc_html_e('Of laad een HTML-bestand', 'avpvh-members'); ?></label></th>
                    <td>
                        <input type="file" id="avpvh-mailing-html" name="html_file" accept=".html,.htm,text/html">
                        <p class="description"><?php esc_html_e('Vervangt de tekst hierboven door de inhoud van het bestand. Scripts en formulieren worden eruit gehaald.', 'avpvh-members'); ?></p>
                    </td>
                </tr>
                <?php
                $sender_addresses = AVPVH_Mailing_Mail::choosable_sender_addresses((string) ($mailing->from_email ?? ''));
                $own_email = AVPVH_Mailings_Admin::test_address();
                $current_user_obj = wp_get_current_user();
                $own_name = $current_user_obj && !empty($current_user_obj->display_name) ? (string) $current_user_obj->display_name : '';
                ?>
                <tr>
                    <th scope="row"><label for="avpvh-mailing-from-name"><?php esc_html_e('Afzendernaam', 'avpvh-members'); ?></label></th>
                    <td>
                        <input type="text" id="avpvh-mailing-from-name" name="from_name" class="regular-text" maxlength="255"
                            placeholder="<?php esc_attr_e('Standaard van verzendlijst', 'avpvh-members'); ?>"
                            value="<?php echo esc_attr((string) ($mailing->from_name ?? '')); ?>">
                        <p class="description"><?php
                            if ($own_name !== '') {
                                /* translators: %s: current user's display name */
                                printf(esc_html__('Optioneel: overschrijft de naam van de verzendlijst (bijvoorbeeld %s).', 'avpvh-members'), esc_html($own_name));
                            } else {
                                esc_html_e('Optioneel: overschrijft de naam van de verzendlijst voor deze mailing.', 'avpvh-members');
                            }
                        ?></p>
                    </td>
                </tr>
                <?php if ($sender_addresses) : ?>
                <tr>
                    <th scope="row"><label for="avpvh-mailing-from-email"><?php esc_html_e('Afzendadres', 'avpvh-members'); ?></label></th>
                    <td>
                        <select id="avpvh-mailing-from-email" name="from_email">
                            <option value=""><?php esc_html_e('Standaard van verzendlijst', 'avpvh-members'); ?></option>
                            <?php foreach ($sender_addresses as $addr) : ?>
                                <option value="<?php echo esc_attr($addr); ?>" <?php selected((string) ($mailing->from_email ?? ''), $addr); ?>><?php echo esc_html($addr); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e('Optioneel: kies een ander FluentSMTP-afzendadres dan de verzendlijst gebruikt.', 'avpvh-members'); ?></p>
                    </td>
                </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row"><label for="avpvh-mailing-reply-to"><?php esc_html_e('Antwoordadres', 'avpvh-members'); ?></label></th>
                    <td>
                        <input type="email" id="avpvh-mailing-reply-to" name="reply_to" class="regular-text" maxlength="255"
                            placeholder="<?php esc_attr_e('Standaard van verzendlijst', 'avpvh-members'); ?>"
                            value="<?php echo esc_attr((string) ($mailing->reply_to ?? '')); ?>">
                        <p class="description"><?php
                            if ($own_email !== '') {
                                /* translators: %s: current user's e-mail address */
                                printf(esc_html__('Optioneel: laat antwoorden naar een ander adres gaan (bijvoorbeeld %s).', 'avpvh-members'), esc_html($own_email));
                            } else {
                                esc_html_e('Optioneel: laat antwoorden naar een ander e-mailadres gaan dan de verzendlijst.', 'avpvh-members');
                            }
                        ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Kopie', 'avpvh-members'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="cc_info" value="1" <?php checked(!empty($mailing->cc_info)); ?>>
                            <?php
                            /* translators: %s: default association info e-mail address */
                            printf(esc_html__('Stuur ook een kopie naar %s', 'avpvh-members'), esc_html(AVPVH_Mailing_Mail::default_reply_to()));
                            ?>
                        </label>
                        <p class="description"><?php esc_html_e('Als dat adres al een groepskopie krijgt, wordt de kopie niet dubbel gestuurd.', 'avpvh-members'); ?></p>
                    </td>
                </tr>
            </table>
            <p class="submit">
                <button type="submit" name="next" value="preview" class="button button-primary"><?php esc_html_e('Opslaan en bekijken', 'avpvh-members'); ?></button>
                <button type="submit" name="next" value="edit" class="button"><?php esc_html_e('Opslaan', 'avpvh-members'); ?></button>
            </p>
        </form>
    <?php endif; ?>

<?php elseif ($view === 'mailing') :
    $mailing = AVPVH_Mailings_Admin::require_mailing(absint($_GET['id'] ?? 0));
    $lists = AVPVH_Mailings::lists_of($mailing);
    ?>
    <h2><?php echo esc_html($mailing->subject !== '' ? $mailing->subject : __('(geen onderwerp)', 'avpvh-members')); ?></h2>
    <p>
        <strong><?php esc_html_e('Status:', 'avpvh-members'); ?></strong> <?php echo esc_html($status_labels[$mailing->status] ?? $mailing->status); ?> ·
        <strong><?php esc_html_e('Verzendlijsten:', 'avpvh-members'); ?></strong> <?php echo esc_html($list_names($mailing)); ?>
        <?php if ($mailing->sent_at) : ?>
            · <strong><?php esc_html_e('Verzonden:', 'avpvh-members'); ?></strong> <?php echo esc_html(mysql2date('j F Y H:i', $mailing->sent_at)); ?>
            <?php esc_html_e('door', 'avpvh-members'); ?> <?php echo esc_html($user_name($mailing->sent_by)); ?>
            <?php if (!empty($mailing->copies)) : ?>
                · <strong><?php esc_html_e('Kopie naar:', 'avpvh-members'); ?></strong> <?php echo esc_html($mailing->copies); ?>
            <?php endif; ?>
        <?php elseif ($lists && AVPVH_Mailing_Mail::copy_addresses($lists, $mailing)) : ?>
            · <strong><?php esc_html_e('Kopie gaat naar:', 'avpvh-members'); ?></strong> <?php echo esc_html(implode(', ', AVPVH_Mailing_Mail::copy_addresses($lists, $mailing))); ?>
        <?php endif; ?>
        <?php if ($lists) :
            $from_name = AVPVH_Mailing_Mail::from_name($lists, $mailing);
            $from_email = AVPVH_Mailing_Mail::from_email($lists, $mailing);
            $reply_to = AVPVH_Mailing_Mail::reply_to($lists, $mailing);
            $from_label = $from_email !== '' ? sprintf('%s <%s>', $from_name, $from_email) : $from_name;
            ?>
            <br><strong><?php esc_html_e('Afzender:', 'avpvh-members'); ?></strong> <?php echo esc_html($from_label); ?> ·
            <strong><?php esc_html_e('Antwoord naar:', 'avpvh-members'); ?></strong> <?php echo esc_html($reply_to); ?>
        <?php endif; ?>
    </p>

    <?php if ($mailing->status === 'draft') :
        $preview = $lists ? AVPVH_Mailings::recipients($lists) : ['recipients' => [], 'skipped' => []];
        $count = count($preview['recipients']);
        $confirm = sprintf(
            /* translators: 1: subject, 2: number of people */
            _n('“%1$s” nu versturen naar %2$s persoon? Dit kan niet worden teruggedraaid.', '“%1$s” nu versturen naar %2$s personen? Dit kan niet worden teruggedraaid.', $count, 'avpvh-members'),
            $mailing->subject,
            number_format_i18n($count)
        );
        ?>
        <div class="avpvh-mailing-actions" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">
            <a class="button" href="<?php echo esc_url(AVPVH_Mailings_Admin::url(['view' => 'edit', 'id' => $mailing->id])); ?>"><?php esc_html_e('Bewerken', 'avpvh-members'); ?></a>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('avpvh_mailing_test'); ?>
                <input type="hidden" name="action" value="avpvh_mailing_test">
                <input type="hidden" name="id" value="<?php echo (int) $mailing->id; ?>">
                <button type="submit" class="button"><?php
                    $test_to = AVPVH_Mailings_Admin::test_address();
                    /* translators: %s: e-mail address */
                    echo $test_to !== '' ? esc_html(sprintf(__('Testmail naar %s', 'avpvh-members'), $test_to)) : esc_html__('Testmail naar mezelf', 'avpvh-members');
                ?></button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-avpvh-confirm="<?php echo esc_attr($confirm); ?>">
                <?php wp_nonce_field('avpvh_mailing_send'); ?>
                <input type="hidden" name="action" value="avpvh_mailing_send">
                <input type="hidden" name="id" value="<?php echo (int) $mailing->id; ?>">
                <button type="submit" class="button button-primary" <?php disabled($count === 0); ?>><?php
                    /* translators: %s: number of people */
                    echo esc_html(sprintf(_n('Versturen naar %s persoon', 'Versturen naar %s personen', $count, 'avpvh-members'), number_format_i18n($count)));
                ?></button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-avpvh-confirm="<?php esc_attr_e('Dit concept verwijderen?', 'avpvh-members'); ?>">
                <?php wp_nonce_field('avpvh_mailing_delete'); ?>
                <input type="hidden" name="action" value="avpvh_mailing_delete">
                <input type="hidden" name="id" value="<?php echo (int) $mailing->id; ?>">
                <button type="submit" class="button button-link-delete"><?php esc_html_e('Concept verwijderen', 'avpvh-members'); ?></button>
            </form>
        </div>
    <?php endif; ?>

    <h3><?php esc_html_e('Zo ziet de e-mail eruit', 'avpvh-members'); ?></h3>
    <?php $preview_html = str_replace('<head>', '<head><base target="_blank">', AVPVH_Mailing_Mail::render($mailing, $lists)); ?>
    <iframe title="<?php esc_attr_e('Voorbeeld van de e-mail', 'avpvh-members'); ?>" sandbox="allow-popups allow-popups-to-escape-sandbox" style="width:100%;max-width:720px;height:560px;border:1px solid #c3c4c7;background:#fff;"
        srcdoc="<?php echo esc_attr($preview_html); ?>"></iframe>

    <?php if ($mailing->status === 'draft') : ?>
        <h3><?php
            /* translators: %s: number of people */
            echo esc_html(sprintf(_n('Ontvangers (%s)', 'Ontvangers (%s)', $count, 'avpvh-members'), number_format_i18n($count)));
        ?></h3>
        <?php if ($count) : ?>
            <p><?php echo esc_html(implode(', ', array_map('avpvh_format_name', $preview['recipients']))); ?></p>
        <?php else : ?>
            <p><em><?php esc_html_e('Nog niemand: kies een verzendlijst met ontvangers.', 'avpvh-members'); ?></em></p>
        <?php endif; ?>
        <?php if ($preview['skipped']) :
            $labels = AVPVH_Mailing_Lists::skip_labels(); ?>
            <details>
                <summary><?php
                    /* translators: %s: number of people */
                    echo esc_html(sprintf(_n('%s persoon op de lijst krijgt deze mailing niet', '%s personen op de lijst krijgen deze mailing niet', count($preview['skipped']), 'avpvh-members'), number_format_i18n(count($preview['skipped']))));
                ?></summary>
                <ul>
                    <?php foreach ($preview['skipped'] as $skip) : ?>
                        <li><?php echo esc_html(avpvh_format_name($skip['member']) . ' — ' . ($labels[$skip['reason']] ?? $skip['reason']) . ' (' . $skip['list'] . ')'); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php else :
        $rows = AVPVH_Mailings::get_recipients($mailing->id);
        $progress = AVPVH_Mailings::progress($rows);
        ?>
        <h3><?php esc_html_e('Ontvangers', 'avpvh-members'); ?></h3>
        <p><?php
            /* translators: 1: sent, 2: failed, 3: still to send */
            echo esc_html(sprintf(__('Verzonden: %1$s · mislukt: %2$s · nog te versturen: %3$s', 'avpvh-members'),
                number_format_i18n($progress['sent']), number_format_i18n($progress['failed']), number_format_i18n($progress['pending'])));
        ?></p>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Naam', 'avpvh-members'); ?></th>
                <?php if ($manager) : ?><th><?php esc_html_e('E-mailadres', 'avpvh-members'); ?></th><?php endif; ?>
                <th><?php esc_html_e('Status', 'avpvh-members'); ?></th>
                <th><?php esc_html_e('Tijdstip', 'avpvh-members'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <td><?php echo esc_html($person_name($row)); ?></td>
                    <?php if ($manager) : ?><td><?php echo esc_html($row->email); ?></td><?php endif; ?>
                    <td><?php
                        echo esc_html(match ($row->status) {
                            'sent'   => __('verzonden', 'avpvh-members'),
                            'failed' => __('mislukt', 'avpvh-members') . ($row->error !== '' ? ': ' . $row->error : ''),
                            default  => __('nog te versturen', 'avpvh-members'),
                        });
                    ?></td>
                    <td><?php echo $row->sent_at ? esc_html(mysql2date('j-n-Y H:i', $row->sent_at)) : '—'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

<?php else :
    $mailings = AVPVH_Mailings::visible(AVPVH_Mailings::get_mailings(), $sendable_ids, $manager, get_current_user_id());
    ?>
    <p class="description"><?php esc_html_e('Een mailing gaat als losse e-mail naar iedereen op de gekozen verzendlijsten; niemand ziet de andere ontvangers. Bewaar eerst een concept, bekijk het en stuur een testmail naar jezelf voor je verstuurt.', 'avpvh-members'); ?></p>
    <?php if (!$mailings) : ?>
        <p><em><?php esc_html_e('Nog geen mailings.', 'avpvh-members'); ?></em></p>
    <?php else : ?>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Onderwerp', 'avpvh-members'); ?></th>
                <th><?php esc_html_e('Verzendlijsten', 'avpvh-members'); ?></th>
                <th><?php esc_html_e('Status', 'avpvh-members'); ?></th>
                <th><?php esc_html_e('Datum', 'avpvh-members'); ?></th>
                <th><?php esc_html_e('Ontvangers', 'avpvh-members'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($mailings as $mailing) : ?>
                <tr>
                    <td><a href="<?php echo esc_url(AVPVH_Mailings_Admin::url(['view' => 'mailing', 'id' => $mailing->id])); ?>"><?php echo esc_html($mailing->subject !== '' ? $mailing->subject : __('(geen onderwerp)', 'avpvh-members')); ?></a></td>
                    <td><?php echo esc_html($list_names($mailing)); ?></td>
                    <td><?php echo esc_html($status_labels[$mailing->status] ?? $mailing->status); ?></td>
                    <td><?php echo esc_html(mysql2date('j-n-Y', (string) ($mailing->sent_at ?: $mailing->updated_at))); ?></td>
                    <td><?php
                        if ($mailing->status === 'draft') {
                            echo '—';
                        } else {
                            echo esc_html(number_format_i18n((int) $mailing->recipient_count));
                            if ((int) $mailing->failed_count) {
                                /* translators: %s: number of failed mails */
                                echo ' ' . esc_html(sprintf(__('(%s mislukt)', 'avpvh-members'), number_format_i18n((int) $mailing->failed_count)));
                            }
                        }
                    ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
<?php endif; ?>
</div>
