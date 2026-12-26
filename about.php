<?php
require_once __DIR__ . '/includes/init.php';

$pageTitle = 'About Us - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="bg-baby-blue border-bottom py-4">
    <div class="container">
        <h1 class="h3 fw-bold mb-1">About BookNest</h1>
        <p class="text-muted mb-0">Connecting independent authors and readers through accessible publishing.</p>
    </div>
</section>

<section class="bn-section">
    <div class="container">
        <div class="row g-4 align-items-start">
            <div class="col-lg-7">
                <h2 class="h4 fw-semibold mb-3">Our Publishing Mission</h2>
                <p>
                    BookNest was built to make book publishing straightforward, transparent, and student-friendly. Whether you are a textbook author sharing technical notes or a novelist publishing your first story collection, BookNest gives you direct control over your work.
                </p>
                <p>
                    Every submitted manuscript goes through an editorial review by our admin team before appearing in the public catalog. Once approved, readers can browse by category, compare eBook and printed physical editions, and order with confidence.
                </p>

                <h3 class="h5 fw-semibold mt-4 mb-2">How Publishing Works</h3>
                <ol class="ps-3 text-muted">
                    <li class="mb-2"><strong>Create an Author Account:</strong> Register as an author and complete your bio and pen name.</li>
                    <li class="mb-2"><strong>Submit Your Book:</strong> Upload your cover image, eBook PDF, choose formats (eBook, Physical, or Both), and set independent prices for each format.</li>
                    <li class="mb-2"><strong>Editorial Approval:</strong> Our admin team reviews the submission and approves it for publication.</li>
                    <li class="mb-0"><strong>Sell With 0% Commission:</strong> Keep 100% of your direct book sales via your own UPI QR or Cash on Delivery and dispatch parcels via India Post Speed Post.</li>
                </ol>
            </div>

            <div class="col-lg-5">
                <div class="bn-form-box bg-subtle-blue">
                    <h3 class="h5 fw-semibold mb-3">Two Flexible Reading Formats</h3>
                    <div class="mb-3 pb-3 border-bottom">
                        <div class="fw-semibold mb-1"><i class="bi bi-file-earmark-pdf me-2 text-primary"></i>Digital eBooks (PDF)</div>
                        <p class="small text-muted mb-0">
                            Affordable, portable, and ready to download immediately after checkout from your Customer Panel. Protected so only verified buyers can download.
                        </p>
                    </div>
                    <div class="mb-3">
                        <div class="fw-semibold mb-1"><i class="bi bi-box-seam me-2 text-primary"></i>Printed Physical Books</div>
                        <p class="small text-muted mb-0">
                            Delivered straight to your shipping address with real-time stock tracking and order status updates from placement to delivery.
                        </p>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <a href="<?= e(url('books.php')) ?>" class="btn btn-primary btn-sm">Browse Catalog</a>
                        <a href="<?= e(url('register_author.php')) ?>" class="btn btn-outline-primary btn-sm">Publish With Us</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
