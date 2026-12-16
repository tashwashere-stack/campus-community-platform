<?php $title = 'Not allowed · Campus Community Platform'; ?>
<section class="card narrow">
  <h1>Not allowed</h1>
  <p>This page needs the <span class="badge"><?= e($role_name) ?></span> role, which your account does not have.</p>
  <?php if ($role_name === 'admin'): ?>
    <p>If you have an admin account, <a href="/admin/login">sign in as admin</a>.</p>
  <?php endif; ?>
  <p><a href="/">Back to home</a></p>
</section>
