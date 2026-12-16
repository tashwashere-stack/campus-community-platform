<?php
// Admin view: list SELLER_PROFILE rows (joined with USERS) and approve / reject them.
$title = 'Review sellers · Campus Community Platform';
?>
<h1>Seller applications</h1>

<nav class="tabs" aria-label="Filter by status">
  <a href="/admin/sellers" class="<?= $status_filter === null ? 'active' : '' ?>">
    All (<?= e(array_sum($counts)) ?>)
  </a>
  <?php foreach ($statuses as $s): ?>
    <a href="/admin/sellers?status=<?= e(urlencode($s)) ?>" class="<?= $status_filter === $s ? 'active' : '' ?>">
      <?= e($s) ?> (<?= e($counts[$s] ?? 0) ?>)
    </a>
  <?php endforeach; ?>
</nav>

<?php if ($applications): ?>
  <table class="table">
    <thead>
      <tr>
        <th>#</th><th>Applicant</th><th>Description</th><th>Applied</th><th>Status</th><th>Action</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($applications as $app): ?>
        <tr>
          <td><?= e($app['seller_id']) ?></td>
          <td>
            <strong><?= e($app['full_name']) ?></strong><br>
            <span class="muted"><?= e($app['email']) ?><?php if ($app['phone']): ?> · <?= e($app['phone']) ?><?php endif; ?></span>
          </td>
          <td class="prewrap"><?= e($app['description']) ?></td>
          <td><?= e(format_date($app['applied_at'])) ?></td>
          <td><span class="status status-<?= e(strtolower($app['approval_status'])) ?>"><?= e($app['approval_status']) ?></span></td>
          <td class="action-cell">
            <?php if ($app['approval_status'] !== 'Approved'): ?>
              <form method="post" action="/admin/sellers/<?= e($app['seller_id']) ?>/approve" class="inline">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <button type="submit" class="btn-approve">Approve</button>
              </form>
            <?php endif; ?>
            <?php if ($app['approval_status'] !== 'Rejected'): ?>
              <?php /* data-confirm is read by public/static/app.js (inline scripts are blocked by the CSP). */ ?>
              <form method="post" action="/admin/sellers/<?= e($app['seller_id']) ?>/reject" class="inline"
                    data-confirm="Reject application #<?= e($app['seller_id']) ?>?">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <button type="submit" class="btn-reject">Reject</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php else: ?>
  <p class="muted">No <?= e($status_filter !== null ? strtolower($status_filter) : '') ?> applications.</p>
<?php endif; ?>
