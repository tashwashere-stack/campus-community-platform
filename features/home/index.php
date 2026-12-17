<?php
/**
 * Homepage (GET /). Variables:
 *   $user              null when signed out; array with 'roles' when signed in
 *   $summary           counts from features/home/queries.php (null if DB is down)
 *   $buildings         campus areas grouped by building, with pickup-point counts
 *   $my_seller_status  'Pending' / 'Approved' / 'Rejected' / null
 */
$isAdmin = $user && in_array('admin', $user['roles'], true);
$isSeller = $user && in_array('seller', $user['roles'], true);
?>
<section class="hero">
  <p class="eyebrow">Campus Community Platform</p>
  <?php if ($user): ?>
    <h1>Welcome back, <?= e($user['full_name']) ?></h1>
    <p class="lead">Signed in as
      <?php foreach ($user['roles'] as $role): ?><span class="badge"><?= e($role) ?></span><?php endforeach; ?>
    </p>
  <?php else: ?>
    <h1>Food and fixes for the whole campus</h1>
    <p class="lead">One account for buying homemade food from fellow students and for reporting campus problems.</p>
    <p class="hero-actions">
      <a class="button" href="/login">Log in</a>
      <a class="button button-secondary" href="/register">Create an account</a>
      <a class="text-link" href="/admin/login">Admin sign-in</a>
    </p>
  <?php endif; ?>
</section>

<?php /* ---- Admin-only panel ---- */ ?>
<?php if ($isAdmin): ?>
  <section class="card admin-panel">
    <div>
      <h2>Admin</h2>
      <?php if ($summary): ?>
        <p><strong><?= e($summary['pending_sellers']) ?></strong> seller application<?= $summary['pending_sellers'] === 1 ? '' : 's' ?> waiting for review.</p>
      <?php endif; ?>
    </div>
    <p class="hero-actions">
      <a class="button btn-admin" href="/admin">Admin portal</a>
      <a class="button button-secondary" href="/admin/sellers?status=Pending">Review sellers</a>
    </p>
  </section>
<?php endif; ?>

<?php /* ---- The two products ---- */ ?>
<div class="two-col">
  <section class="card product">
    <h2>CampusBites</h2>
    <p>Students sell homemade meals and snacks. Browse each day's listings, order before the cut-off, and collect at a pickup point.</p>
    <?php if ($summary): ?>
      <p class="muted"><?= e(plural($summary['approved_sellers'], 'approved seller')) ?> ·
        <?= e($summary['food_categories']) ?> food categories · <?= e($summary['pickup_points']) ?> pickup points</p>
    <?php endif; ?>
    <?php if ($user): ?>
      <p><a href="/food">Browse today's food →</a></p>
      <?php if ($isSeller): ?>
        <p>You are an approved seller. <a href="/menu">Manage my menu and daily listings →</a></p>
      <?php elseif ($my_seller_status === 'Pending'): ?>
        <p>Your seller application is <span class="status status-pending">Pending</span>.</p>
      <?php elseif ($my_seller_status === 'Rejected'): ?>
        <p>Your seller application was <span class="status status-rejected">Rejected</span>. You can apply again.</p>
      <?php endif; ?>
      <a href="/seller/apply"><?= $my_seller_status ? 'View my seller application' : 'Apply to become a seller' ?> →</a>
    <?php else: ?>
      <a href="/login?next=/seller/apply">Log in to apply as a seller →</a>
    <?php endif; ?>
  </section>

  <section class="card product">
    <h2>CivicFix</h2>
    <p>Report broken lights, blocked drains and other campus problems with photos. Field officers fix them, and you can follow every status change.</p>
    <?php if ($summary): ?>
      <p class="muted"><?= e($summary['issue_categories']) ?> issue categories · <?= e($summary['campus_areas']) ?> campus areas</p>
    <?php endif; ?>
    <?php if ($user): ?>
      <p><a href="/civicfix/new">Report an issue →</a> · <a href="/civicfix">See campus issues</a></p>
    <?php else: ?>
      <a href="/login?next=/civicfix">Log in to report an issue →</a>
    <?php endif; ?>
  </section>
</div>

<?php /* ---- Campus areas (shared by both products), grouped by building ---- */ ?>
<?php if ($buildings): ?>
  <section class="card">
    <h2>Campus areas</h2>
    <p class="muted">Pickup points and reported issues are located by building, floor and zone.</p>
    <div class="stats">
      <?php foreach ($buildings as $b): ?>
        <div class="stat">
          <span class="stat-value"><?= e($b['building']) ?></span>
          <span class="stat-label"><?= e($b['areas']) ?> areas · <?= e(plural($b['pickup_points'], 'pickup point')) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>
