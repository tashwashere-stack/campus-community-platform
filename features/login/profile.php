<?php $title = 'My profile · Campus Community Platform'; ?>
<h1>My profile</h1>

<section class="card">
  <h2>Your account</h2>
  <dl class="details">
    <dt>User ID</dt><dd><?= e($user['user_id']) ?></dd>
    <dt>Email</dt><dd><?= e($user['email']) ?></dd>
    <dt>Phone</dt><dd><?= e($user['phone'] ?: '—') ?></dd>
    <dt>Member since</dt><dd><?= e(format_date($user['created_at'])) ?></dd>
    <dt>Roles</dt>
    <dd>
      <?php foreach ($user['roles'] as $role): ?>
        <span class="badge"><?= e($role) ?></span>
      <?php endforeach; ?>
      <?php if (!$user['roles']): ?><span class="muted">No roles yet</span><?php endif; ?>
    </dd>
  </dl>
</section>

<section class="card">
  <h2>What you can do</h2>
  <ul class="actions">
    <li><a href="/seller/apply">Apply to sell food on CampusBites</a> or check your application status.</li>
    <?php if (in_array('admin', $user['roles'], true)): ?>
      <li><a href="/admin/sellers">Review seller applications</a> (admin).</li>
    <?php endif; ?>
  </ul>
</section>
