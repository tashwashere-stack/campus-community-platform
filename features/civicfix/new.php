<?php
/**
 * Report an issue (GET/POST /civicfix/new). Variables:
 *   $form        what the user typed (kept after an error; photos are not)
 *   $categories  issue categories; $areas  all campus areas ("Building / Floor / Spot")
 *   $max_files   photo limit
 */
$title = 'Report an issue · Campus Community Platform';

// Group the areas by building for the dropdown (text before the first " / ").
$areasByBuilding = [];
foreach ($areas as $a) {
    $building = explode(' / ', $a['area_name'], 2)[0];
    $areasByBuilding[$building][] = $a;
}
?>
<p><a href="/civicfix">← Back to issues</a></p>
<h1>Report an issue</h1>

<section class="card">
  <form method="post" action="/civicfix/new" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
    <label>Title
      <input type="text" name="title" value="<?= e($form['title']) ?>" required maxlength="150" placeholder="e.g. Leaking sink in the cafeteria">
    </label>
    <div class="filter-grid">
      <label>Category
        <select name="category_id" required>
          <option value="">Choose a category</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= e($c['category_id']) ?>"<?= $form['category_id'] === (string) $c['category_id'] ? ' selected' : '' ?>><?= e($c['category_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Where on campus
        <select name="area_id" required>
          <option value="">Choose a campus area</option>
          <?php foreach ($areasByBuilding as $building => $buildingAreas): ?>
            <optgroup label="<?= e($building) ?>">
              <?php foreach ($buildingAreas as $a): ?>
                <option value="<?= e($a['area_id']) ?>"<?= $form['area_id'] === (string) $a['area_id'] ? ' selected' : '' ?>><?= e($a['area_name']) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <label>What is wrong?
      <textarea name="description" rows="5" required maxlength="2000"><?= e($form['description']) ?></textarea>
    </label>
    <label>Photos <span class="muted">(optional: up to <?= e($max_files) ?> JPEG, PNG or WebP images, 5 MB each)</span>
      <input type="file" name="images[]" multiple accept="image/jpeg,image/png,image/webp">
    </label>
    <button type="submit">Submit report</button>
  </form>
</section>
