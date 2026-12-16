<?php
/**
 * One listing (GET /food/{listing_id}). Variable: $listing, from
 * FoodDiscoveryQueries::findListing(), with 'allergens', 'is_open' and
 * 'matches_my_allergies', and 'photo_ids' (the dish's photos).
 */
$title = $listing['item_name'] . ' · Campus Community Platform';
$soldOut = $listing['available_quantity'] === 0;
?>
<p><a href="/food">← Back to all food</a></p>

<p class="eyebrow"><?= e($listing['category_name']) ?></p>
<h1><?= e($listing['item_name']) ?></h1>

<p>
  <span class="price">Tk <?= e($listing['unit_price']) ?></span>
  <?php if ($listing['is_open']): ?>
    <span class="status status-approved">Open for orders</span>
  <?php elseif ($soldOut): ?>
    <span class="status status-pending">Sold out</span>
  <?php else: ?>
    <span class="status status-pending">Ordering closed</span>
  <?php endif; ?>
  <?php if ($listing['matches_my_allergies']): ?>
    <span class="status status-rejected">Contains your allergens</span>
  <?php endif; ?>
</p>

<?php if ($listing['photo_ids']): ?>
  <div class="dish-gallery">
    <?php foreach ($listing['photo_ids'] as $photoId): ?>
      <img src="/menu/photos/<?= e($photoId) ?>" alt="Photo of <?= e($listing['item_name']) ?>">
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="two-col">
  <section class="card">
    <h2>The dish</h2>
    <?php if ($listing['description']): ?>
      <p class="prewrap"><?= e($listing['description']) ?></p>
    <?php endif; ?>
    <dl class="details">
      <dt>Allergens</dt>
      <dd>
        <?php foreach ($listing['allergens'] as $name): ?><span class="badge"><?= e($name) ?></span><?php endforeach; ?>
        <?php if (!$listing['allergens']): ?><span class="muted">None listed</span><?php endif; ?>
      </dd>
      <dt>Remaining</dt><dd><?= e($listing['available_quantity']) ?></dd>
      <dt>Order by</dt><dd><?= e(format_date($listing['cutoff_at'], 'H:i, d M Y')) ?></dd>
    </dl>
  </section>

  <section class="card">
    <h2>Pickup</h2>
    <dl class="details">
      <dt>Pickup point</dt><dd><?= e($listing['location_name']) ?></dd>
      <dt>Campus area</dt><dd><?= e($listing['area_name']) ?></dd>
      <?php if ($listing['pickup_description']): ?>
        <dt>Where exactly</dt><dd><?= e($listing['pickup_description']) ?></dd>
      <?php endif; ?>
    </dl>
  </section>
</div>

<section class="card">
  <h2>Seller: <?= e($listing['seller_name']) ?></h2>
  <p class="prewrap"><?= e($listing['seller_description']) ?></p>
</section>
