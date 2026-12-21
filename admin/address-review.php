<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- single-execution admin-page template
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the query string only picks the member to show; every change is a nonce-checked admin-post handler
if (!AVPVH_Roles::can_manage_members() || !AVPVH_Roles::can_view_address_history()) {
    wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
}

$cases = AVPVH_Address_Cleanup::find_review_cases();
$selected = absint(wp_unslash($_GET['member_id'] ?? 0));
$history_url = static fn(int $id): string => add_query_arg(
    ['page' => 'avpvh-member-detail', 'id' => $id, 'tab' => 'contact', 'section' => 'addresses'],
    admin_url('admin.php')
) . '#avpvh-address-history';
$format_date = static fn(?string $date, string $empty): string => $date && $date !== '0000-00-00'
    ? wp_date('j M Y', strtotime($date)) : $empty;
?>
<div class="wrap avpvh-address-review">
    <h1><?php esc_html_e('Adresvragen', 'avpvh-members'); ?></h1>
    <p><?php esc_html_e('Klik op een vraag om de volledige adresgeschiedenis van die persoon te bekijken, van oud naar nieuw. Je ziet ook de adressen waarover geen vraag is.', 'avpvh-members'); ?></p>
    <p class="description"><?php esc_html_e('Hier staan overlappende adresperiodes en adressen die als onjuist zijn gemarkeerd. Een overlap vertelt niet wanneer iemand werkelijk verhuisde. Wijzig alleen gegevens die je kunt bevestigen. Opgeloste vragen verdwijnen vanzelf uit dit overzicht.', 'avpvh-members'); ?></p>

    <?php if ($selected && !isset($cases[$selected])) : ?>
        <div class="notice notice-info inline"><p>
            <?php esc_html_e('Voor deze persoon staat geen adresvraag meer open.', 'avpvh-members'); ?>
            <a href="<?php echo esc_url($history_url($selected)); ?>"><?php esc_html_e('Bekijk de adreshistorie', 'avpvh-members'); ?></a>
        </p></div>
    <?php endif; ?>

    <?php if (!$cases) : ?>
        <p><?php esc_html_e('Er staan geen adresvragen open.', 'avpvh-members'); ?></p>
    <?php else : ?>
        <p><?php echo esc_html(sprintf(
            /* translators: %d: number of people */
            _n('%d persoon met een adresvraag.', '%d personen met adresvragen.', count($cases), 'avpvh-members'),
            count($cases)
        )); ?></p>
    <?php endif; ?>

    <?php foreach ($cases as $member_id => $case) :
        $affected = [];
        foreach ($case['overlaps'] as $pair) {
            $affected[(int) $pair['left']->id] = true;
            $affected[(int) $pair['right']->id] = true;
        }
        $name = avpvh_format_name($case['member'], 'list');
        $question = $case['overlaps']
            ? __('Welke woonperiodes kloppen voor deze adressen?', 'avpvh-members')
            : __('Wat is het juiste adres voor de gemarkeerde gegevens?', 'avpvh-members');
        ?>
        <details class="avpvh-address-review-case" name="avpvh-address-question" id="persoon-<?php echo esc_attr($member_id); ?>"<?php echo $selected === $member_id ? ' open' : ''; ?>>
            <summary><strong><?php echo esc_html($name); ?></strong> <span><?php echo esc_html($question); ?></span></summary>
            <div class="avpvh-address-review-content">
                <h2><?php echo esc_html($name); ?></h2>
                <ul class="avpvh-address-review-questions">
                    <?php foreach ($case['overlaps'] as $pair) : ?>
                        <li><?php echo esc_html(sprintf(
                            /* translators: 1: first address, 2: second address */
                            __('Welke woonperiodes kloppen voor %1$s en %2$s? De opgeslagen periodes overlappen.', 'avpvh-members'),
                            AVPVH_Address_Cleanup::format(AVPVH_Address_Cleanup::fields($pair['left'])),
                            AVPVH_Address_Cleanup::format(AVPVH_Address_Cleanup::fields($pair['right']))
                        )); ?></li>
                    <?php endforeach; ?>
                    <?php foreach ($case['incorrect'] as $incorrect) : ?>
                        <li><?php echo esc_html(sprintf(
                            /* translators: %s: address */
                            __('Wat is het juiste adres voor %s?', 'avpvh-members'),
                            AVPVH_Address_Cleanup::format(AVPVH_Address_Cleanup::fields($incorrect))
                        )); ?>
                            <?php echo esc_html($incorrect->incorrect_reason ?? ''); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <h3><?php esc_html_e('Volledige adresgeschiedenis', 'avpvh-members'); ?></h3>
                <div class="avpvh-address-review-table">
                    <table class="widefat striped">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e('Vanaf', 'avpvh-members'); ?></th>
                            <th scope="col"><?php esc_html_e('Tot en met', 'avpvh-members'); ?></th>
                            <th scope="col"><?php esc_html_e('Straat en huisnummer', 'avpvh-members'); ?></th>
                            <th scope="col"><?php esc_html_e('Postcode', 'avpvh-members'); ?></th>
                            <th scope="col"><?php esc_html_e('Woonplaats', 'avpvh-members'); ?></th>
                            <th scope="col"><?php esc_html_e('Land', 'avpvh-members'); ?></th>
                            <th scope="col"><?php esc_html_e('Aandachtspunt', 'avpvh-members'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($case['addresses'] as $address) : ?>
                            <tr<?php echo isset($affected[(int) $address->id]) || !empty($address->is_incorrect) ? ' class="avpvh-address-review-attention"' : ''; ?>>
                                <td><?php echo esc_html($format_date($address->valid_from, __('Onbekend', 'avpvh-members'))); ?></td>
                                <td><?php echo esc_html($format_date($address->valid_until, __('Geen einddatum', 'avpvh-members'))); ?></td>
                                <td><?php echo esc_html(AVPVH_Address_Normalizer::format_street_line($address)); ?></td>
                                <td><?php echo esc_html($address->postal_code); ?></td>
                                <td><?php echo esc_html($address->city); ?></td>
                                <td><?php echo esc_html($address->country); ?></td>
                                <td>
                                    <?php if (isset($affected[(int) $address->id])) : ?>
                                        <span class="avpvh-address-fit avpvh-address-fit--warning"><?php esc_html_e('Periode overlapt', 'avpvh-members'); ?></span>
                                    <?php endif; ?>
                                    <?php echo AVPVH_Address_Cleanup::outdated_badge($address, $case['member']->status); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p><a class="button button-primary" href="<?php echo esc_url($history_url($member_id)); ?>"><?php esc_html_e('Adreshistorie bewerken', 'avpvh-members'); ?></a></p>
            </div>
        </details>
    <?php endforeach; ?>
</div>
