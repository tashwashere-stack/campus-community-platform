<?php
/**
 * Browse food (GET /food). Variables:
 *   $listings         open listings after the filters, each with 'allergens'
 *                     and 'matches_my_allergies'
 *   $categories, $sellers, $pickup_points, $areas, $allergens   dropdown options
 *   $my_allergen_ids  the signed-in user's saved allergies ([] when signed out)
 *   $form             the filter text as typed, to refill the form
 */
$title = 'Browse food · Campus Community Platform';
$isFiltered = $form['keyword'] !== '' || $form['category_id'] !== '' || $form['seller_id'] !== ''
    || $form['pickup_id'] !== '' || $form['area_id'] !== '' || $form['min_price'] !== ''
    || $form['max_price'] !== '' || $form['hide_allergens'];
?>
<p class="eyebrow">CampusBites</p>
<h1>Browse food</h1>
<p class="lead"><?= e(plural(count($listings), 'open listing')) ?><?= $isFiltered ? ' match your filters' : ' today' ?>. Order before the cut-off and collect at the pickup point.</p>

<section class="card">
  <h2>Filter</h2>
  <form method="get" action="/food">
    <div class="filter-grid">
      <label>Dish name
        <input type="search" name="keyword" value="<?= e($form['keyword']) ?>" maxlength="100" placeholder="e.g. biryani">
      </label>
      <label>Category
        <select name="category_id">
          <option value="">All categories</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= e($c['category_id']) ?>"<?= $form['category_id'] === (string) $c['category_id'] ? ' selected' : '' ?>><?= e($c['category_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Seller
        <select name="seller_id">
          <option value="">All sellers</option>
          <?php foreach ($sellers as $s): ?>
            <option value="<?= e($s['seller_id']) ?>"<?= $form['seller_id'] === (string) $s['seller_id'] ? ' selected' : '' ?>><?= e($s['full_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Pickup point
        <select name="pickup_id">
          <option value="">Any pickup point</option>
          <?php foreach ($pickup_points as $p): ?>
            <option value="<?= e($p['pickup_id']) ?>"<?= $form['pickup_id'] === (string) $p['pickup_id'] ? ' selected' : '' ?>><?= e($p['location_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Campus area
        <select name="area_id">
          <option value="">Anywhere on campus</option>
          <?php foreach ($areas as $a): ?>
            <option value="<?= e($a['area_id']) ?>"<?= $form['area_id'] === (string) $a['area_id'] ? ' selected' : '' ?>><?= e($a['area_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Min price (Tk)
        <input type="number" name="min_price" value="<?= e($form['min_price']) ?>" min="0" step="0.01">
      </label>
      <label>Max price (Tk)
        <input type="number" name="max_price" value="<?= e($form['max_price']) ?>" min="0" step="0.01">
      </label>
    </div>
    <?php if ($user): ?>
      <label class="check">
        <input type="checkbox" name="hide_allergens" value="1"<?= $form['hide_allergens'] ? ' checked' : '' ?>>
        Hide dishes with my allergens
      </label>
    <?php endif; ?>
    <p class="form-actions">
      <button type="submit">Apply filters</button>
      <?php if ($isFiltered): ?><a href="/food">Clear filters</a><?php endif; ?>
    </p>
  </form>
</section>

<?php if ($user): ?>
  <section class="card">
    <h2>My allergies</h2>
    <p class="muted">Dishes containing these are marked, and hidden when you tick "Hide dishes with my allergens".</p>
    <form method="post" action="/food/allergies">
      <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
      <p>
        <?php foreach ($allergens as $a): ?>
          <label class="check">
            <input type="checkbox" name="allergen_ids[]" value="<?= e($a['allergen_id']) ?>"<?= in_array($a['allergen_id'], $my_allergen_ids, true) ? ' checked' : '' ?>>
            <?= e($a['allergen_name']) ?>
          </label>
        <?php endforeach; ?>
      </p>
      <button type="submit" class="button-secondary">Save allergies</button>
    </form>
  </section>
<?php else: ?>
  <p class="muted"><a href="/login?next=/food">Log in</a> to save your allergies and hide dishes that contain them.</p>
<?php endif; ?>

<?php if ($listings): ?>
  <div class="two-col">
    <?php foreach ($listings as $l): ?>
      <section class="card listing">
        <a href="/food/<?= e($l['listing_id']) ?>" class="listing-cover">
          <?php if ($l['first_photo_id'] !== null): ?>
            <img src="/menu/photos/<?= e($l['first_photo_id']) ?>" alt="<?= e($l['item_name']) ?>">
          <?php else: ?>
            <span class="no-photo">No photo yet</span>
          <?php endif; ?>
        </a>
        <h2><a href="/food/<?= e($l['listing_id']) ?>"><?= e($l['item_name']) ?></a></h2>
        <p>
          <span class="badge"><?= e($l['category_name']) ?></span>
          <span class="price">Tk <?= e($l['unit_price']) ?></span>
        </p>
        <?php if ($l['matches_my_allergies']): ?>
          <p><span class="status status-rejected">Contains your allergens</span></p>
        <?php endif; ?>
        <dl class="details">
          <dt>Seller</dt><dd><?= e($l['seller_name']) ?></dd>
          <dt>Pickup</dt><dd><?= e($l['location_name']) ?><br><span class="muted"><?= e($l['area_name']) ?></span></dd>
          <dt>Left</dt><dd><?= e($l['available_quantity']) ?></dd>
          <dt>Order by</dt><dd><?= e(format_date($l['cutoff_at'], 'H:i, d M')) ?></dd>
          <dt>Allergens</dt>
          <dd>
            <?php foreach ($l['allergens'] as $name): ?><span class="badge"><?= e($name) ?></span><?php endforeach; ?>
            <?php if (!$l['allergens']): ?><span class="muted">None listed</span><?php endif; ?>
          </dd>
        </dl>
      </section>
    <?php endforeach; ?>
  </div>
<?php else: ?>
  <section class="card">
    <p>No open listings match these filters.</p>
    <?php if ($isFiltered): ?><p><a href="/food">Clear filters</a> to see everything on sale today.</p><?php endif; ?>
  </section>
<?php endif; ?>
