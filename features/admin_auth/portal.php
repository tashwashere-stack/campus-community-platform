<?php
// Admin portal (GET /admin). Only reachable through require_admin().
$title = 'Admin portal · Campus Community Platform';
?>
<p class="eyebrow">Admin portal</p>
<h1>Welcome, <?= e($user['full_name']) ?></h1>

<div class="stats">
  <a class="stat <?= $counts['pending_sellers'] ? 'stat-alert' : '' ?>" href="/admin/sellers?status=Pending">
    <span class="stat-value"><?= e($counts['pending_sellers']) ?></span>
    <span class="stat-label">Pending seller applications</span>
  </a>
  <div class="stat">
    <span class="stat-value"><?= e($counts['approved_sellers']) ?></span>
    <span class="stat-label">Approved sellers</span>
  </div>
  <div class="stat">
    <span class="stat-value"><?= e($counts['total_users']) ?></span>
    <span class="stat-label">Registered users</span>
  </div>
  <div class="stat">
    <span class="stat-value"><?= e($counts['campus_areas']) ?></span>
    <span class="stat-label">Campus areas</span>
  </div>
</div>

<section class="card">
  <h2>Admin tools</h2>
  <ul class="actions">
    <li><a href="/admin/sellers?status=Pending">Review seller applications</a>: approve or reject CampusBites sellers.</li>
  </ul>
  <p class="muted">More tools (campus areas, issue assignment, analytics) will appear here as features are added.</p>
</section>

<div class="two-col">
  <section class="card">
    <h2>Users per role</h2>
    <table class="table compact">
      <thead><tr><th>Role</th><th>Users</th></tr></thead>
      <tbody>
        <?php foreach ($roles as $row): ?>
          <tr><td><span class="badge"><?= e($row['role_name']) ?></span></td><td><?= e($row['total']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <section class="card">
    <h2>Admins</h2>
    <ul class="plain-list">
      <?php foreach ($admins as $a): ?>
        <li><strong><?= e($a['full_name']) ?></strong> <span class="muted"><?= e($a['email']) ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>
