<?php
/**
 * Dedicated admin sign-in (POST /admin/login).
 * The server checks the password AND the 'admin' role in HAS_ROLE + ROLE;
 * non-admin accounts are refused here even with the right password.
 */
$title = 'Admin sign-in · Campus Community Platform';
?>
<section class="card narrow admin-card">
  <p class="eyebrow">Admin portal</p>
  <h1>Admin sign-in</h1>

  <?php if ($user && !in_array('admin', $user['roles'], true)): ?>
    <p class="flash flash-info">You are signed in as <?= e($user['full_name']) ?>, who is not an admin.
      Signing in here will switch to the admin account.</p>
  <?php endif; ?>

  <form method="post" action="/admin/login">
    <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
    <?php if ($next_url): ?><input type="hidden" name="next" value="<?= e($next_url) ?>"><?php endif; ?>
    <label>Admin email
      <input type="email" name="email" value="<?= e($email) ?>" required autofocus autocomplete="username">
    </label>
    <label>Password
      <input type="password" name="password" required autocomplete="current-password">
    </label>
    <button type="submit" class="btn-admin">Sign in as admin</button>
  </form>
  <p class="muted">Not an admin? <a href="/login">Regular login</a></p>
</section>

<?php if ($demo_accounts): ?>
  <section class="card narrow demo-hint">
    <h2>Demo admin</h2>
    <p class="muted">Seeded by <code>db/schema.sql</code>. Shown because <code>DEMO_MODE=1</code>; never use it outside a demo.</p>
    <table class="demo-table">
      <?php foreach ($demo_accounts as $acct): ?>
        <tr><td><code><?= e($acct['email']) ?></code></td><td><code><?= e($acct['password']) ?></code></td></tr>
      <?php endforeach; ?>
    </table>
  </section>
<?php endif; ?>
