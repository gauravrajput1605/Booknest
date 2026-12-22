<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'create') {
        $name = trim((string)($_POST['name'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        if ($name === '') {
            set_flash('danger', 'Category name is required.');
        } else {
            $slug = make_slug($name, $pdo, 'categories');
            $stmt = $pdo->prepare("INSERT INTO categories (name, slug, description) VALUES (?, ?, ?)");
            $stmt->execute([$name, $slug, $description ?: null]);
            set_flash('success', 'Category added successfully.');
        }
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        if ($id > 0 && $name !== '') {
            $slug = make_slug($name, $pdo, 'categories', $id);
            $stmt = $pdo->prepare("UPDATE categories SET name = ?, slug = ?, description = ? WHERE id = ?");
            $stmt->execute([$name, $slug, $description ?: null, $id]);
            set_flash('success', 'Category updated.');
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM books WHERE category_id = ?");
        $countStmt->execute([$id]);
        if ((int)$countStmt->fetchColumn() > 0) {
            set_flash('danger', 'Cannot delete this category because books are assigned to it.');
        } else {
            $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);
            set_flash('info', 'Category deleted.');
        }
    }

    redirect(url('admin/categories.php'));
}

$categories = $pdo->query("
    SELECT c.*, COUNT(b.id) AS book_count
    FROM categories c
    LEFT JOIN books b ON b.category_id = c.id
    GROUP BY c.id
    ORDER BY c.name ASC
")->fetchAll();

$pageTitle = 'Manage Categories - ' . APP_NAME;
$activeMenu = 'categories';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Manage Book Categories</h1>
    <p class="small text-muted mb-0">Add, edit, or remove book categories used across the bookstore.</p>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="bn-form-box">
            <h2 class="h6 fw-semibold mb-3">Add New Category</h2>
            <form method="POST" action="<?= e(url('admin/categories.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Category Name *</label>
                    <input type="text" name="name" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Short Description</label>
                    <textarea name="description" rows="2" class="form-control"></textarea>
                </div>
                <button type="submit" class="btn btn-primary btn-sm w-100">Add Category</button>
            </form>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="bn-table-wrap">
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Category Name</th>
                            <th>Description</th>
                            <th>Books</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categories as $cat): ?>
                            <tr>
                                <form method="POST" action="<?= e(url('admin/categories.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="id" value="<?= (int)$cat['id'] ?>">
                                    <td>
                                        <input type="text" name="name" class="form-control form-control-sm" value="<?= e($cat['name']) ?>" required>
                                    </td>
                                    <td>
                                        <input type="text" name="description" class="form-control form-control-sm" value="<?= e($cat['description'] ?? '') ?>">
                                    </td>
                                    <td class="small"><?= (int)$cat['book_count'] ?></td>
                                    <td class="text-nowrap">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">Save</button>
                                </form>
                                        <?php if ((int)$cat['book_count'] === 0): ?>
                                            <form method="POST" action="<?= e(url('admin/categories.php')) ?>" class="d-inline" onsubmit="return confirm('Delete this category?');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$cat['id'] ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
