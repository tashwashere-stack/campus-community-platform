<?php
/**
 * Shows one of:
 *   * no application yet        -> the application form
 *   * Pending / Approved        -> status only (a second application is not allowed)
 *   * Rejected                  -> status + form to re-apply
 */
$title = 'Seller application · Campus Community Platform';
?>
<h1>Become a CampusBites seller</h1>

<?php if ($application): ?>
  <section class="card">
    <h2>Your application</h2>
    <dl class="details">
      <dt>Application #</dt><dd><?= e($application['seller_id']) ?></dd>
      <dt>Status</dt>
      <dd><span class="status status-<?= e(strtolower($application['approval_status'])) ?>"><?= e($application['approval_status']) ?></span></dd>
      <dt>Applied at</dt><dd><?= e(format_date($application['applied_at'], 'd M Y, H:i')) ?></dd>
      <dt>Description</dt><dd class="prewrap"><?= e($application['description']) ?></dd>
    </dl>

    <?php if ($application['approval_status'] === 'Pending'): ?>
      <p class="muted">An admin will review your application. You can only have one application at a time.</p>
    <?php elseif ($application['approval_status'] === 'Approved'): ?>
      <p>You are an approved seller. The <span class="badge">seller</span> role has been added to your account.</p>
    <?php else: ?>
      <p>Your application was rejected. You can update your description and apply again below.</p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if (!$application || $application['approval_status'] === 'Rejected'): ?>
  <section class="card">
    <h2><?= $application ? 'Apply again' : 'Application form' ?></h2>
    <form method="post" action="/seller/apply">
      <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
      <label>What will you sell?
        <span class="muted">(<?= e($min_length) ?>–<?= e($max_length) ?> characters: food, cooking style, when you are available)</span>
        <textarea name="description" rows="5" required minlength="<?= e($min_length) ?>" maxlength="<?= e($max_length) ?>"><?= e($description) ?></textarea>
      </label>
      <button type="submit">Submit application</button>
    </form>
  </section>
<?php endif; ?>
