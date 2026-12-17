<?php
/**
 * templates/layout.php — the shared page frame.
 * Variables: $page_title, $content (the page's HTML), $user, $messages, $csrf_token.
 * Every value from the database or the visitor is printed through e().
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($page_title) ?></title>
  <link rel="stylesheet" href="/static/style.css">
  <!-- Anti-forgery token for this session; every POST form also carries it as a hidden field. -->
  <meta name="csrf-token" content="<?= e($csrf_token) ?>">
  <script src="/static/app.js" defer></script>
</head>
<body>
  <header class="topbar">
    <a class="brand" href="/">Campus Community</a>
    <nav>
      <!-- The menu changes with who is signed in and which roles they hold. -->
      <a href="/">Home</a>
      <?php if ($user): ?>
        <a href="/food">Browse Food</a>
        <a href="/civicfix">CivicFix</a>
        <?php if (in_array('seller', $user['roles'], true)): ?>
          <a href="/menu">My Menu</a>
        <?php endif; ?>
        <a href="/seller/apply">Seller application</a>
        <?php if (in_array('admin', $user['roles'], true)): ?>
          <a href="/admin">Admin portal</a>
          <a href="/admin/sellers">Review sellers</a>
        <?php endif; ?>
        <a class="who" href="/me"><?= e($user['full_name']) ?></a>
        <form method="post" action="/logout" class="inline">
          <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
          <button type="submit" class="link-button">Log out</button>
        </form>
      <?php else: ?>
        <a href="/login">Log in</a>
        <a href="/register">Sign up</a>
        <a href="/admin/login">Admin</a>
      <?php endif; ?>
    </nav>
  </header>

  <main class="container">
    <?php foreach ($messages as $message): ?>
      <div class="flash flash-<?= e($message['category']) ?>" role="status"><?= e($message['text']) ?></div>
    <?php endforeach; ?>

    <?= $content /* already-escaped HTML from the page template */ ?>
  </main>
</body>
</html>
