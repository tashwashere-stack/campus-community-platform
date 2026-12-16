<?php
/**
 * My menu (GET /menu). Variables:
 *   $items          my menu items (with 'allergens' and 'listing_count')
 *   $listings       my daily listings (with 'is_open'), newest first
 *   $categories, $allergens, $pickup_points   form options
 *   $item_form      the "Add menu item" fields (kept after an error)
 *   $max_photos     how many photos a dish can have
 *   $listing_form   the "Publish daily listing" fields (kept after an error)
 */
$title = 'My menu · Campus Community Platform';
$openCount = count(array_filter($listings, fn (array $l): bool => (bool) $l['is_open']));
?>
<p class="eyebrow">CampusBites seller</p>
<h1>My menu</h1>

<div class="stats">
  <div class="stat">
    <span class="stat-value"><?= e(count($items)) ?></span>
    <span class="stat-label">Menu items</span>
  </div>
  <div class="stat">
    <span class="stat-value"><?= e($openCount) ?></span>
    <span class="stat-label">Listings open for orders</span>
  </div>
  <div class="stat">
    <span class="stat-value"><?= e(count($listings) - $openCount) ?></span>
    <span class="stat-label">Sold out or closed listings</span>
  </div>
</div>

<div class="two-col">
  <section class="card">
    <h2>Add menu item</h2>
    <form method="post" action="/menu" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
      <label>Dish name
        <input type="text" name="item_name" value="<?= e($item_form['item_name']) ?>" required maxlength="100" placeholder="e.g. Chicken Biryani">
      </label>
      <label>Category
        <select name="category_id" required>
          <option value="">Choose a category</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= e($c['category_id']) ?>"<?= $item_form['category_id'] === (string) $c['category_id'] ? ' selected' : '' ?>><?= e($c['category_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Description <span class="muted">(optional)</span>
        <textarea name="description" rows="3" maxlength="1000"><?= e($item_form['description']) ?></textarea>
      </label>
      <p><strong>Contains</strong> <span class="muted">(tick every allergen in the dish)</span><br>
        <?php foreach ($allergens as $a): ?>
          <label class="check">
            <input type="checkbox" name="allergen_ids[]" value="<?= e($a['allergen_id']) ?>"<?= in_array($a['allergen_id'], $item_form['allergen_ids'], true) ? ' checked' : '' ?>>
            <?= e($a['allergen_name']) ?>
          </label>
        <?php endforeach; ?>
      </p>
      <label>Photos <span class="muted">(optional, up to <?= e($max_photos) ?>; JPEG, PNG or WebP, 5 MB each)</span>
        <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple>
      </label>
      <button type="submit">Add menu item</button>
    </form>
  </section>

  <section class="card">
    <h2>Publish daily listing</h2>
    <?php if ($items): ?>
      <form method="post" action="/menu/listings">
        <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
        <label>Menu item
          <select name="item_id" required>
            <option value="">Choose one of your dishes</option>
            <?php foreach ($items as $i): ?>
              <option value="<?= e($i['item_id']) ?>"<?= $listing_form['item_id'] === (string) $i['item_id'] ? ' selected' : '' ?>><?= e($i['item_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Pickup point
          <select name="pickup_id" required>
            <option value="">Choose a pickup point</option>
            <?php foreach ($pickup_points as $p): ?>
              <option value="<?= e($p['pickup_id']) ?>"<?= $listing_form['pickup_id'] === (string) $p['pickup_id'] ? ' selected' : '' ?>><?= e($p['location_name']) ?> (<?= e($p['area_name']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="filter-grid">
          <label>Date
            <input type="date" name="listing_date" value="<?= e($listing_form['listing_date']) ?>" required>
          </label>
          <label>Order cut-off
            <input type="time" name="order_cutoff_time" value="<?= e($listing_form['order_cutoff_time']) ?>" required>
          </label>
          <label>Price (Tk)
            <input type="number" name="unit_price" value="<?= e($listing_form['unit_price']) ?>" min="0" step="0.01" required>
          </label>
          <label>Quantity
            <input type="number" name="available_quantity" value="<?= e($listing_form['available_quantity']) ?>" min="0" step="1" required>
          </label>
        </div>
        <button type="submit">Publish listing</button>
      </form>
    <?php else: ?>
      <p class="muted">Add a menu item first; then you can list it for a day.</p>
    <?php endif; ?>
  </section>
</div>

<section class="card">
  <h2>Menu items</h2>
  <?php if ($items): ?>
    <table class="table">
      <thead><tr><th>Photo</th><th>Dish</th><th>Category</th><th>Allergens</th><th>Listings</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($items as $i): ?>
          <tr>
            <td>
              <?php if ($i['first_photo_id'] !== null): ?>
                <img class="dish-thumb" src="/menu/photos/<?= e($i['first_photo_id']) ?>" alt="<?= e($i['item_name']) ?>">
                <?php if ($i['photo_count'] > 1): ?><br><span class="muted"><?= e($i['photo_count']) ?> photos</span><?php endif; ?>
              <?php else: ?>
                <a class="dish-thumb no-photo" href="/menu/<?= e($i['item_id']) ?>/edit">Add photo</a>
              <?php endif; ?>
            </td>
            <td><strong><?= e($i['item_name']) ?></strong><?php if ($i['description']): ?><br><span class="muted"><?= e($i['description']) ?></span><?php endif; ?></td>
            <td><span class="badge"><?= e($i['category_name']) ?></span></td>
            <td>
              <?php foreach ($i['allergens'] as $name): ?><span class="badge"><?= e($name) ?></span><?php endforeach; ?>
              <?php if (!$i['allergens']): ?><span class="muted">None</span><?php endif; ?>
            </td>
            <td><?= e($i['listing_count']) ?></td>
            <td class="action-cell">
              <a class="button button-secondary" href="/menu/<?= e($i['item_id']) ?>/edit">Edit</a>
              <form method="post" action="/menu/<?= e($i['item_id']) ?>/delete" class="inline"
                    data-confirm="Delete <?= e($i['item_name']) ?> from your menu?">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <button type="submit" class="btn-reject">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <p class="muted">No menu items yet. Add your first dish above.</p>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Daily listings</h2>
  <?php if ($listings): ?>
    <table class="table">
      <thead><tr><th>Listing</th><th>Update price, stock, pickup and cut-off</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($listings as $l): ?>
          <tr>
            <td>
              <strong><?= e($l['item_name']) ?></strong> <span class="muted">#<?= e($l['listing_id']) ?></span><br>
              <?= e(format_date($l['listing_date'], 'd M Y')) ?><br>
              <?php if ($l['is_open']): ?>
                <span class="status status-approved">Open</span>
              <?php elseif ($l['available_quantity'] === 0): ?>
                <span class="status status-pending">Sold out</span>
              <?php else: ?>
                <span class="status status-pending">Closed</span>
              <?php endif; ?>
            </td>
            <td>
              <form method="post" action="/menu/listings/<?= e($l['listing_id']) ?>/edit" class="row-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <label>Price (Tk)
                  <input type="number" name="unit_price" value="<?= e($l['unit_price']) ?>" min="0" step="0.01" required>
                </label>
                <label>Qty
                  <input type="number" name="available_quantity" value="<?= e($l['available_quantity']) ?>" min="0" step="1" required>
                </label>
                <label>Cut-off
                  <input type="time" name="order_cutoff_time" value="<?= e(substr($l['order_cutoff_time'], 0, 5)) ?>" required>
                </label>
                <label>Pickup
                  <select name="pickup_id" required>
                    <?php foreach ($pickup_points as $p): ?>
                      <option value="<?= e($p['pickup_id']) ?>"<?= $l['pickup_id'] === $p['pickup_id'] ? ' selected' : '' ?>><?= e($p['location_name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <button type="submit" class="button-secondary">Save</button>
              </form>
            </td>
            <td class="action-cell">
              <form method="post" action="/menu/listings/<?= e($l['listing_id']) ?>/delete" class="inline"
                    data-confirm="Delete listing #<?= e($l['listing_id']) ?> (<?= e($l['item_name']) ?>)?">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <button type="submit" class="btn-reject">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <p class="muted">No daily listings yet.</p>
  <?php endif; ?>
</section>
