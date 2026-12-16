<?php
/**
 * One page, two modes:
 *   $mode === 'login'     -> email + password form   (POST /login)
 *   $mode === 'register'  -> sign-up form             (POST /register)
 * $form holds what the user typed, so it is kept after an error.
 * Passwords are never sent back to the page.
 */
$title = ($mode === 'login' ? 'Log in' : 'Sign up') . ' · Campus Community Platform';
?>
<?php if ($mode === 'login'): ?>

  <section class="card narrow">
    <h1>Log in</h1>
    <form method="post" action="/login">
      <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
      <?php /* Where to go after signing in (only set when a protected page sent us here) */ ?>
      <?php if ($next_url): ?><input type="hidden" name="next" value="<?= e($next_url) ?>"><?php endif; ?>
      <label>Email
        <input type="email" name="email" value="<?= e($form['email'] ?? '') ?>" required autofocus autocomplete="username">
      </label>
      <label>Password
        <input type="password" name="password" required autocomplete="current-password">
      </label>
      <button type="submit">Log in</button>
    </form>
    <p class="muted">No account yet? <a href="/register">Sign up</a> ·
      Admin? <a href="/admin/login">Admin sign-in</a></p>
  </section>

  <?php if ($demo_accounts): ?>
    <section class="card narrow demo-hint">
      <h2>Demo accounts</h2>
      <p class="muted">Seeded by <code>db/schema.sql</code> for the class demo. Shown because <code>DEMO_MODE=1</code>; never use it outside a demo.</p>
      <table class="demo-table">
        <?php foreach ($demo_accounts as $acct): ?>
          <tr><td><?= e($acct['label']) ?></td><td><code><?= e($acct['email']) ?></code></td><td><code><?= e($acct['password']) ?></code></td></tr>
        <?php endforeach; ?>
      </table>
    </section>
  <?php endif; ?>

<?php else: ?>

  <section class="card narrow">
    <h1>Create an account</h1>
    <form method="post" action="/register">
      <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
      <label>Full name
        <input type="text" name="full_name" value="<?= e($form['full_name'] ?? '') ?>" required maxlength="100" autofocus>
      </label>
      <label>Email
        <input type="email" name="email" value="<?= e($form['email'] ?? '') ?>" required maxlength="255" autocomplete="username">
      </label>
      <label>Phone <span class="muted">(optional)</span>
        <input type="tel" name="phone" value="<?= e($form['phone'] ?? '') ?>" maxlength="20">
      </label>
      <label>Password <span class="muted">(at least 8 characters)</span>
        <input type="password" name="password" required minlength="8" autocomplete="new-password">
      </label>
      <label>Confirm password
        <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password">
      </label>
      <button type="submit">Create account</button>
    </form>
    <p class="muted">Already registered? <a href="/login">Log in</a></p>
  </section>

<?php endif; ?>
