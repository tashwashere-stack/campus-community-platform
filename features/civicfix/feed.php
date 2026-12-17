<?php
/**
 * CivicFix issue feed (GET /civicfix). Variables:
 *   $issues      rows from CivicFixQueries::listIssues() (with first_image_id, image_count)
 *   $categories, $areas, $statuses   filter options
 *   $filters     the filters in effect (null = all); $mine = "My reports" tab
 * Admins also get a Delete button on each issue.
 */
$title = 'CivicFix issues · Campus Community Platform';
$statusClass = fn (string $s): string => match ($s) {
    'Resolved'    => 'status-approved',
    'In Progress' => 'status-progress',
    default       => 'status-pending',
};
$isAdmin = in_array('admin', $user['roles'], true);
$isFiltered = $filters['status'] !== null || $filters['category_id'] !== null || $filters['area_id'] !== null;
?>
<p class="eyebrow">CivicFix</p>
<div class="page-head">
  <h1>Campus issues</h1>
  <a class="button" href="/civicfix/new">+ Report an issue</a>
</div>

<nav class="tabs" aria-label="Whose reports">
  <a href="/civicfix" class="<?= $mine ? '' : 'active' ?>">All issues</a>
  <a href="/civicfix?mine=1" class="<?= $mine ? 'active' : '' ?>">My reports</a>
</nav>

<section class="card">
  <form method="get" action="/civicfix">
    <?php if ($mine): ?><input type="hidden" name="mine" value="1"><?php endif; ?>
    <div class="filter-grid">
      <label>Status
        <select name="status">
          <option value="">Any status</option>
          <?php foreach ($statuses as $s): ?>
            <option value="<?= e($s) ?>"<?= $filters['status'] === $s ? ' selected' : '' ?>><?= e($s) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Category
        <select name="category_id">
          <option value="">All categories</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= e($c['category_id']) ?>"<?= $filters['category_id'] === $c['category_id'] ? ' selected' : '' ?>><?= e($c['category_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Campus area
        <select name="area_id">
          <option value="">Anywhere on campus</option>
          <?php foreach ($areas as $a): ?>
            <option value="<?= e($a['area_id']) ?>"<?= $filters['area_id'] === $a['area_id'] ? ' selected' : '' ?>><?= e($a['area_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <p class="form-actions">
      <button type="submit">Apply filters</button>
      <?php if ($isFiltered): ?><a href="/civicfix<?= $mine ? '?mine=1' : '' ?>">Clear filters</a><?php endif; ?>
    </p>
  </form>
</section>

<p class="muted"><?= e(plural(count($issues), $mine ? 'report' : 'issue')) ?><?= $isFiltered ? ' match your filters' : '' ?>.</p>

<?php if ($issues): ?>
  <?php foreach ($issues as $issue): ?>
    <section class="card issue-row">
      <a class="issue-thumb" href="/civicfix/<?= e($issue['issue_id']) ?>">
        <?php if ($issue['first_image_id'] !== null): ?>
          <img src="/civicfix/images/<?= e($issue['first_image_id']) ?>" alt="Photo of: <?= e($issue['title']) ?>" loading="lazy">
        <?php else: ?>
          <span class="muted">No photo</span>
        <?php endif; ?>
      </a>
      <div>
        <h2><a href="/civicfix/<?= e($issue['issue_id']) ?>"><?= e($issue['title']) ?></a></h2>
        <p>
          <span class="status <?= e($statusClass($issue['status'])) ?>"><?= e($issue['status']) ?></span>
          <span class="badge"><?= e($issue['category_name']) ?></span>
        </p>
        <p class="muted">
          <?= e($issue['area_name']) ?> · reported by <?= e($issue['reporter_name']) ?>
          on <?= e(format_date($issue['created_at'], 'd M Y, H:i')) ?>
          <?php if ($issue['image_count'] > 0): ?> · <?= e(plural($issue['image_count'], 'photo')) ?><?php endif; ?>
        </p>
        <?php if ($isAdmin): ?>
          <form method="post" action="/civicfix/<?= e($issue['issue_id']) ?>/delete" class="inline"
                data-confirm="Delete issue #<?= e($issue['issue_id']) ?> and its photos? This cannot be undone.">
            <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
            <button type="submit" class="btn-reject">Delete</button>
          </form>
        <?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>
<?php else: ?>
  <section class="card">
    <p><?= $mine ? 'You have not reported any issues' : 'No issues' ?><?= $isFiltered ? ' match these filters' : ' yet' ?>.</p>
    <p><a href="/civicfix/new">Report an issue</a></p>
  </section>
<?php endif; ?>
