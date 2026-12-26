<?php
/**
 * Reusable Public Footer
 */
?>
</main>

<footer class="bn-footer border-top mt-auto pt-5 pb-4">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-4 col-md-6">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="bn-logo-mark"><i class="bi bi-book-half"></i></span>
                    <span class="fw-bold fs-5">BookNest</span>
                </div>
                <p class="text-muted small mb-2">
                    An independent book publication and online bookstore connecting emerging authors with curious readers through both digital eBooks and printed editions.
                </p>
                <p class="text-muted small mb-0">
                    <i class="bi bi-geo-alt me-1"></i> MG Road, Pune, Maharashtra 411001
                </p>
            </div>

            <div class="col-lg-2 col-md-6 col-6">
                <h6 class="fw-semibold mb-3">Explore</h6>
                <ul class="list-unstyled small bn-footer-links">
                    <li><a href="<?= e(url('index.php')) ?>">Home</a></li>
                    <li><a href="<?= e(url('books.php')) ?>">Browse Books</a></li>
                    <li><a href="<?= e(url('books.php?format=ebook')) ?>">eBooks</a></li>
                    <li><a href="<?= e(url('books.php?format=physical')) ?>">Physical Books</a></li>
                </ul>
            </div>

            <div class="col-lg-3 col-md-6 col-6">
                <h6 class="fw-semibold mb-3">Publishing & Accounts</h6>
                <ul class="list-unstyled small bn-footer-links">
                    <li><a href="<?= e(url('register_author.php')) ?>">Become an Author</a></li>
                    <li><a href="<?= e(url('register_customer.php')) ?>">Customer Registration</a></li>
                    <li><a href="<?= e(url('login.php')) ?>">Account Login</a></li>
                    <li><a href="<?= e(url('about.php')) ?>">About BookNest</a></li>
                </ul>
            </div>

            <div class="col-lg-3 col-md-6">
                <h6 class="fw-semibold mb-3">Contact Us</h6>
                <ul class="list-unstyled small text-muted mb-2">
                    <li class="mb-1"><i class="bi bi-envelope me-2"></i>support@booknest.local</li>
                    <li class="mb-1"><i class="bi bi-telephone me-2"></i>+91 20 2450 1122</li>
                    <li class="mb-1"><i class="bi bi-clock me-2"></i>Mon - Sat, 9:30 AM - 6:00 PM</li>
                </ul>
                <a href="<?= e(url('contact.php')) ?>" class="btn btn-outline-primary btn-sm">Send a Message</a>
            </div>
        </div>

        <hr class="my-4 bn-divider">

        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-center small text-muted gap-2">
            <span>&copy; <?= date('Y') ?> BookNest Publishing &amp; Bookstore. All rights reserved.</span>
            <span>Diploma Final-Year Project &bull; PHP &amp; MySQL</span>
        </div>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= e(url('assets/js/main.js')) ?>?v=<?= @filemtime(ROOT_PATH . '/assets/js/main.js') ?: 1 ?>"></script>
</body>
</html>
