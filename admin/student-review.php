<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- admin template included within AVPVH_Admin
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the query string only carries the notice after a nonce-checked admin-post redirect
if (!AVPVH_Roles::can_manage_members()) {
    wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
}
$today = current_time('Y-m-d');
$rules = AVPVH_Student_Review::rules($today);
$pending = $rules ? array_filter(AVPVH_DB::get_members(['status' => 'active']),
    static fn($member) => AVPVH_Student_Review::needs_review($member, $rules, $today)) : [];
?>
<div class="wrap">
    <h1><?php esc_html_e('Studentstatus controleren', 'avpvh-members'); ?></h1>
    <p><a href="<?php echo esc_url(admin_url('admin.php?page=avpvh-members')); ?>"><?php esc_html_e('Terug naar Ledenbeheer', 'avpvh-members'); ?></a></p>
    <?php if (!empty($_GET['confirmed'])) : ?>
        <div class="notice notice-success"><p><?php esc_html_e('Bevestiging opgeslagen. Je kunt dit aanpassen in het profiel.', 'avpvh-members'); ?></p></div>
    <?php endif; ?>
    <?php if (!$rules) : ?>
        <p><?php esc_html_e('Er is dit jaar geen studententarief met een bruikbare leeftijdsgrens voor contributie of kamp.', 'avpvh-members'); ?></p>
    <?php else : ?>
        <p><?php esc_html_e('Actieve leden jonger dan 26 jaar van wie de studentstatus nog niet is gecontroleerd. Als alleen het geboortejaar bekend is, is de leeftijd geschat.', 'avpvh-members'); ?></p>
        <ul>
            <?php foreach ($rules as $rule) : ?>
                <li><?php printf(
                    /* translators: 1: activity type, 2: minimum age, 3: reference date */
                    esc_html__('%1$s vanaf %2$d jaar op %3$s', 'avpvh-members'),
                    esc_html($rule['name']), (int) $rule['min'], esc_html(wp_date('d-m-Y', strtotime($rule['date'])))
                ); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if (!$pending) : ?>
            <p><?php esc_html_e('Er zijn geen studentstatussen meer te controleren.', 'avpvh-members'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Lid', 'avpvh-members'); ?></th>
                    <th scope="col"><?php esc_html_e('Leeftijd nu', 'avpvh-members'); ?></th>
                    <th scope="col"><?php esc_html_e('Studentstatus', 'avpvh-members'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($pending as $member) :
                    $id = (int) $member->id;
                    $profile = method_exists('AVPVH_Nav_Auth', 'profile_url') ? AVPVH_Nav_Auth::profile_url() : home_url('/member-profile/');
                    ?>
                    <tr>
                        <th scope="row"><a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $id], admin_url('admin.php'))); ?>"><?php echo esc_html(avpvh_format_name($member)); ?></a></th>
                        <td><?php echo (int) AVPVH_Student_Review::age($member, $today); ?> <?php if (empty($member->birth_date)) { esc_html_e('(geschat)', 'avpvh-members'); } ?></td>
                        <td>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <?php wp_nonce_field('avpvh_confirm_non_student_' . $id); ?>
                                <input type="hidden" name="action" value="avpvh_confirm_non_student">
                                <input type="hidden" name="member_id" value="<?php echo esc_attr($id); ?>">
                                <button type="submit" class="button"><?php esc_html_e('Bevestig dat dit lid geen scholier of student is', 'avpvh-members'); ?></button>
                                <a class="button" href="<?php echo esc_url(add_query_arg(['member_id' => $id], $profile) . '#is_student'); ?>"><?php esc_html_e('Profiel bewerken', 'avpvh-members'); ?></a>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    <?php endif; ?>
</div>
