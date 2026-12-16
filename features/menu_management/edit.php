<?php
/**
 * Edit one of my menu items (GET/POST /menu/{item_id}/edit). Variables:
 *   $item        the item as stored (for the heading and the form action)
 *   $form        the fields to show (stored values, or what was typed after an error)
 *   $categories, $allergens   form options
 *   $photos      the dish's stored photos (image_id, image_path)
 *   $max_photos  how many photos a dish can have
 */
$title = 'Edit ' . $item['item_name'] . ' · Campus Community Platform';
$room = max(0, $max_photos - count($photos));
?>
<p><a href="/menu">← Back to my menu</a></p>
<h1>Edit <?= e($item['item_name']) ?></h1>

<section class="card narrow-wide">
  <h2>Photos <span class="muted">(<?= e(count($photos)) ?> of <?= e($max_photos) ?>)</span></h2>
  <?php if ($photos): ?>
    <div class="dish-photos">
      <?php foreach ($photos as $p): ?>
        <figure>
          <img src="/menu/photos/<?= e($p['image_id']) ?>" alt="Photo of <?= e($item['item_name']) ?>">
          <form method="post" action="/menu/<?= e($item['item_id']) ?>/photos/<?= e($p['image_id']) ?>/delete"
                data-confirm="Remove this photo?">
            <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
            <button type="submit" class="btn-reject">Remove</button>
          </form>
        </figure>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <p class="muted">No photos yet. Buyers see your dish's first photo on Browse Food.</p>
  <?php endif; ?>
</section>

<section class="card narrow-wide">
  <form method="post" action="/menu/<?= e($item['item_id']) ?>/edit" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
    <label>Dish name
      <input type="text" name="item_name" value="<?= e($form['item_name']) ?>" required maxlength="100">
    </label>
    <label>Category
      <select name="category_id" required>
        <option value="">Choose a category</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= e($c['category_id']) ?>"<?= $form['category_id'] === (string) $c['category_id'] ? ' selected' : '' ?>><?= e($c['category_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Description <span class="muted">(optional)</span>
      <textarea name="description" rows="4" maxlength="1000"><?= e($form['description']) ?></textarea>
    </label>
    <p><strong>Contains</strong> <span class="muted">(tick every allergen in the dish)</span><br>
      <?php foreach ($allergens as $a): ?>
        <label class="check">
          <input type="checkbox" name="allergen_ids[]" value="<?= e($a['allergen_id']) ?>"<?= in_array($a['allergen_id'], $form['allergen_ids'], true) ? ' checked' : '' ?>>
          <?= e($a['allergen_name']) ?>
        </label>
      <?php endforeach; ?>
    </p>
    <?php if ($room > 0): ?>
      <label>Add photos <span class="muted">(up to <?= e($room) ?> more; JPEG, PNG or WebP, 5 MB each)</span>
        <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple>
      </label>
    <?php else: ?>
      <p class="muted">This dish has the maximum of <?= e($max_photos) ?> photos. Remove one above to add another.</p>
    <?php endif; ?>
    <p class="form-actions">
      <button type="submit">Save changes</button>
      <a href="/menu">Cancel</a>
    </p>
  </form>
</section>
