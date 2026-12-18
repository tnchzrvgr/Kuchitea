<footer class="band mt-5 kc-foot">
  <div class="container py-5">
    <div class="row g-4 align-items-start">
      <div class="col-lg-5">
        <img src="<?= e(legacy_asset('assets/img/logo.png')) ?>" alt="Ku Chí Tea" style="height:56px">
        <p class="text-secondary mt-3 mb-0" style="max-width:34ch">Taiwanese milk tea and snacks, brewed fresh since 2019.</p>
        <a class="foot-social mt-3" href="<?= e(FACEBOOK_URL) ?>" target="_blank" rel="noopener" aria-label="Ku Chí Tea on Facebook" title="Ku Chí Tea on Facebook"><i class="bi bi-facebook"></i></a>
      </div>
      <div class="col-6 col-lg-3">
        <h2 class="foot-title">Explore</h2>
        <ul class="list-unstyled d-grid gap-2 mb-0">
          <li><a href="<?= e(url('index.php#featured')) ?>">Featured</a></li>
          <li><a href="<?= e(url('index.php#branches')) ?>">Branches</a></li>
          <li><a href="<?= e(FACEBOOK_URL) ?>" target="_blank" rel="noopener"><i class="bi bi-facebook me-1"></i> Facebook</a></li>
        </ul>
      </div>
      <div class="col-6 col-lg-4">
        <h2 class="foot-title">How to order</h2>
        <p class="text-secondary small mb-0">Pick a branch and place your order. No account needed. Pay at the cashier with your queue number, take the pager, and wait for it to buzz. Ask the cashier for a sticker card: fill it up and get one free drink.</p>
      </div>
    </div>
    <div class="foot-base d-flex flex-wrap justify-content-between gap-2 small text-secondary">
      <span>&copy; 2019 Ku Chí Tea. All rights reserved.</span>
    </div>
  </div>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= e(legacy_asset('assets/js/app.js')) ?>"></script>
<?= $pageScript ?? '' ?>
</body></html>