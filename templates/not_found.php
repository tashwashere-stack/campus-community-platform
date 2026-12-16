<?php $title = 'Page not found · Campus Community Platform'; ?>
<section class="card narrow">
  <?php if ($status === 405): ?>
    <h1>Not allowed here</h1>
    <p>This address does not accept that kind of request.</p>
  <?php else: ?>
    <h1>Page not found</h1>
    <p>There is no page at this address.</p>
  <?php endif; ?>
  <p><a href="/">Back to home</a></p>
</section>
