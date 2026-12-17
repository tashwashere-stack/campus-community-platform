<?php
/**
 * One issue (GET /civicfix/{issue_id}). Variables:
 *   $issue      row from CivicFixQueries::findIssue()
 *   $image_ids  its photo ids, served by /civicfix/images/{id}
 * Admins also see a Delete button (POST /civicfix/{issue_id}/delete).
 */
$title = $issue['title'] . ' · CivicFix · Campus Community Platform';
$statusClass = match ($issue['status']) {
    'Resolved'    => 'status-approved',
    'In Progress' => 'status-progress',
    default       => 'status-pending',
};
?>
<p><a href="/civicfix">← Back to issues</a></p>

<p class="eyebrow">CivicFix issue #<?= e($issue['issue_id']) ?></p>
<h1><?= e($issue['title']) ?></h1>
<p><span class="status <?= e($statusClass) ?>"><?= e($issue['status']) ?></span></p>

<?php if (in_array('admin', $user['roles'], true)): ?>
  <form method="post" action="/civicfix/<?= e($issue['issue_id']) ?>/delete" class="inline"
        data-confirm="Delete issue #<?= e($issue['issue_id']) ?> and its photos? This cannot be undone.">
    <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
    <button type="submit" class="btn-reject">Delete issue</button>
  </form>
<?php endif; ?>

<section class="card">
  <dl class="details">
    <dt>Category</dt><dd><span class="badge"><?= e($issue['category_name']) ?></span></dd>
    <dt>Where</dt><dd><?= e($issue['area_name']) ?></dd>
    <dt>Reported by</dt><dd><?= e($issue['reporter_name']) ?></dd>
    <dt>Reported on</dt><dd><?= e(format_date($issue['created_at'], 'd M Y, H:i')) ?></dd>
    <dt>Description</dt><dd class="prewrap"><?= e($issue['description']) ?></dd>
  </dl>
</section>

<section class="card">
  <h2>Photos</h2>
  <?php if ($image_ids): ?>
    <div class="photo-grid">
      <?php foreach ($image_ids as $n => $imageId): ?>
        <a href="/civicfix/images/<?= e($imageId) ?>">
          <img src="/civicfix/images/<?= e($imageId) ?>" alt="Photo <?= e($n + 1) ?> of this issue">
        </a>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <p class="muted">No photos were attached to this report.</p>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Progress</h2>
  <p class="muted">Status timeline and resolution updates will appear here.</p>
</section>
