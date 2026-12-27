<?php
/**
 * Modular Payment Service Layer
 *
 * Strictly separated payment drivers:
 *   1. Demo Payment Service (Simulated academic presentation flow — no real money or Cashfree calls)
 *   2. Cashfree Sandbox Payment Service (Modular integration hook for Cashfree Sandbox)
 *   3. Cashfree Production Payment Service (Isolated production integration hook)
 */

require_once __DIR__ . '/../config/payment_config.php';

/* ==========================================================================
   1. DEMO PAYMENT SERVICE (SIMULATED INTERNAL LEDGER)
   ========================================================================== */

/**
 * Fetch authoritative cart items for a customer during Demo Checkout.
 */
function demo_fetch_cart_items(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare("
        SELECT c.id AS cart_id, c.book_id, c.format_type, c.quantity,
               b.title, b.author_id, b.status AS book_status, b.ebook_file,
               a.pen_name AS author_name,
               bf.is_available,
               bp.price AS unit_price,
               COALESCE(inv.stock_quantity, 0) AS stock_quantity
        FROM cart c
        INNER JOIN books b ON b.id = c.book_id
        INNER JOIN authors a ON a.id = b.author_id
        LEFT JOIN book_formats bf ON bf.book_id = c.book_id AND bf.format_type = c.format_type
        LEFT JOIN book_prices bp ON bp.book_id = c.book_id AND bp.format_type = c.format_type
        LEFT JOIN inventory inv ON inv.book_id = c.book_id
        WHERE c.user_id = ?
        ORDER BY c.id ASC
    ");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/**
 * Create ONE order and ONE pending demo payment session for all cart items (supports multiple authors).
 */
function demo_create_order_and_session(PDO $pdo, array $user, array $shipping = [], string $paymentMethod = 'demo_upi'): array
{
    $allowedMethods = ['demo_upi'];
    if (!in_array($paymentMethod, $allowedMethods, true)) {
        $paymentMethod = 'demo_upi';
    }

    $pdo->beginTransaction();
    try {
        $freshItems = demo_fetch_cart_items($pdo, (int)$user['id']);
        if (!$freshItems) {
            throw new RuntimeException('Your cart is empty.');
        }

        $serverTotal = 0.0;
        $orderHasPhysical = false;
        $orderHasEbook = false;

        foreach ($freshItems as $item) {
            if ($item['book_status'] !== 'approved' || (int)$item['is_available'] !== 1) {
                throw new RuntimeException('"' . $item['title'] . '" is no longer available for purchase.');
            }
            $unitPrice = (float)$item['unit_price'];
            if ($unitPrice <= 0) {
                throw new RuntimeException('Invalid server price for "' . $item['title'] . '".');
            }
            $qty = ($item['format_type'] === 'ebook') ? 1 : (int)$item['quantity'];
            if ($qty <= 0) {
                throw new RuntimeException('Invalid quantity for "' . $item['title'] . '".');
            }

            if ($item['format_type'] === 'physical') {
                $orderHasPhysical = true;
                $lockStmt = $pdo->prepare("SELECT stock_quantity FROM inventory WHERE book_id = ? FOR UPDATE");
                $lockStmt->execute([$item['book_id']]);
                $currentStock = (int)$lockStmt->fetchColumn();
                if ($currentStock < $qty) {
                    throw new RuntimeException('Insufficient stock for "' . $item['title'] . '". Available: ' . $currentStock);
                }
            } else {
                $orderHasEbook = true;
            }

            $serverTotal += round($unitPrice * $qty, 2);
        }
        $serverTotal = round($serverTotal, 2);

        if ($orderHasPhysical) {
            $requiredShip = ['shipping_name', 'shipping_phone', 'shipping_address', 'shipping_city', 'shipping_state', 'shipping_pincode'];
            foreach ($requiredShip as $rk) {
                if (trim((string)($shipping[$rk] ?? '')) === '') {
                    throw new RuntimeException('Please fill in all delivery address fields for physical books.');
                }
            }
        }

        $orderNumber = 'BN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $sessionToken = 'DEMO_SES_' . strtoupper(bin2hex(random_bytes(8)));

        $orderStmt = $pdo->prepare("
            INSERT INTO orders (
                order_number, user_id, total_amount, payment_status, order_status, is_demo,
                shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode
            ) VALUES (?, ?, ?, 'pending', 'placed', 1, ?, ?, ?, ?, ?, ?)
        ");
        $orderStmt->execute([
            $orderNumber,
            $user['id'],
            $serverTotal,
            $orderHasPhysical ? trim((string)($shipping['shipping_name'] ?? '')) : ($user['name'] ?? null),
            $orderHasPhysical ? trim((string)($shipping['shipping_phone'] ?? '')) : ($user['phone'] ?? null),
            $orderHasPhysical ? trim((string)($shipping['shipping_address'] ?? '')) : null,
            $orderHasPhysical ? trim((string)($shipping['shipping_city'] ?? '')) : null,
            $orderHasPhysical ? trim((string)($shipping['shipping_state'] ?? '')) : null,
            $orderHasPhysical ? trim((string)($shipping['shipping_pincode'] ?? '')) : null,
        ]);
        $orderId = (int)$pdo->lastInsertId();

        $itemInsert = $pdo->prepare("
            INSERT INTO order_items (order_id, book_id, format_type, quantity, unit_price, subtotal, ebook_access, author_approval_status)
            VALUES (?, ?, ?, ?, ?, ?, 'locked', 'not_required')
        ");
        $stockDecrement = $pdo->prepare("
            UPDATE inventory SET stock_quantity = stock_quantity - ? WHERE book_id = ? AND stock_quantity >= ?
        ");

        foreach ($freshItems as $item) {
            $qty = ($item['format_type'] === 'ebook') ? 1 : (int)$item['quantity'];
            $unitPrice = (float)$item['unit_price'];
            $lineSubtotal = round($unitPrice * $qty, 2);

            $itemInsert->execute([
                $orderId,
                $item['book_id'],
                $item['format_type'],
                $qty,
                $unitPrice,
                $lineSubtotal,
            ]);

            if ($item['format_type'] === 'physical') {
                $stockDecrement->execute([$qty, $item['book_id'], $qty]);
                if ($stockDecrement->rowCount() === 0) {
                    throw new RuntimeException('Stock update failed for "' . $item['title'] . '".');
                }
            }
        }

        $sessStmt = $pdo->prepare("
            INSERT INTO demo_payment_sessions (session_token, order_id, user_id, amount, currency, payment_method, gateway_mode, status)
            VALUES (?, ?, ?, ?, ?, ?, 'demo', 'pending')
        ");
        $sessStmt->execute([
            $sessionToken,
            $orderId,
            $user['id'],
            $serverTotal,
            CURRENCY_CODE,
            $paymentMethod,
        ]);

        log_payment_audit(
            $pdo,
            null,
            $orderId,
            (int)$user['id'],
            'customer',
            'demo_session_created',
            'Created Demo Payment Session ' . $sessionToken . ' for Order ' . $orderNumber . ' (Total: ' . format_price($serverTotal) . ')'
        );

        // Clear cart only after creating pending order & reserved stock
        $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$user['id']]);
        $pdo->commit();

        return [
            'order_id'      => $orderId,
            'order_number'  => $orderNumber,
            'session_token' => $sessionToken,
            'amount'        => $serverTotal,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Load demo payment session, order items, and author-wise allocation breakdown for a customer.
 */
function demo_get_session_details(PDO $pdo, string $sessionToken, int $userId, bool $isAdmin = false): ?array
{
    $sql = "
        SELECT s.*, o.order_number, o.total_amount, o.payment_status AS order_payment_status,
               o.order_status, o.is_demo AS order_is_demo, o.created_at AS order_created_at,
               o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode,
               p.id AS payment_id, p.verification_status, p.paid_at
        FROM demo_payment_sessions s
        INNER JOIN orders o ON o.id = s.order_id
        LEFT JOIN payments p ON p.order_id = o.id AND p.is_demo = 1
        WHERE s.session_token = ?
    ";
    $params = [$sessionToken];
    if (!$isAdmin) {
        $sql .= " AND s.user_id = ?";
        $params[] = $userId;
    }
    $sql .= " LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $session = $stmt->fetch();
    if (!$session) {
        return null;
    }

    $itemsStmt = $pdo->prepare("
        SELECT oi.*, b.title, b.author_id, b.cover_image, b.ebook_file, a.pen_name AS author_name
        FROM order_items oi
        INNER JOIN books b ON b.id = oi.book_id
        INNER JOIN authors a ON a.id = b.author_id
        WHERE oi.order_id = ?
        ORDER BY oi.id ASC
    ");
    $itemsStmt->execute([$session['order_id']]);
    $items = $itemsStmt->fetchAll();

    $authorSplits = [];
    foreach ($items as $it) {
        $aid = (int)$it['author_id'];
        if (!isset($authorSplits[$aid])) {
            $authorSplits[$aid] = [
                'author_id'   => $aid,
                'author_name' => $it['author_name'],
                'amount'      => 0.0,
                'books'       => [],
            ];
        }
        $authorSplits[$aid]['amount'] += (float)$it['subtotal'];
        $authorSplits[$aid]['books'][] = $it['title'] . ' (' . format_badge_label($it['format_type']) . ')';
    }

    $allocStmt = $pdo->prepare("
        SELECT apa.*, a.pen_name AS author_name, b.title AS book_title
        FROM author_payment_allocations apa
        INNER JOIN authors a ON a.id = apa.author_id
        INNER JOIN books b ON b.id = apa.book_id
        WHERE apa.order_id = ?
        ORDER BY apa.id ASC
    ");
    $allocStmt->execute([$session['order_id']]);
    $allocations = $allocStmt->fetchAll();

    return [
        'session'      => $session,
        'items'        => $items,
        'author_split' => array_values($authorSplits),
        'allocations'  => $allocations,
    ];
}

/**
 * Process simulated payment outcome on the backend inside an ACID transaction.
 * Never trusts frontend state, never touches non-demo orders, and prevents duplicate transactions.
 */
function demo_process_payment_simulation(PDO $pdo, string $sessionToken, int $customerUserId, string $outcome, string $paymentMethod = 'demo_upi'): array
{
    if (!in_array($outcome, ['success', 'fail', 'cancel'], true)) {
        throw new InvalidArgumentException('Invalid demo payment simulation action.');
    }

    $pdo->beginTransaction();
    try {
        $sStmt = $pdo->prepare("
            SELECT s.*, o.order_number, o.total_amount, o.payment_status AS order_payment_status, o.is_demo AS order_is_demo
            FROM demo_payment_sessions s
            INNER JOIN orders o ON o.id = s.order_id
            WHERE s.session_token = ? AND s.user_id = ? AND s.gateway_mode = 'demo' AND o.is_demo = 1
            FOR UPDATE
        ");
        $sStmt->execute([$sessionToken, $customerUserId]);
        $session = $sStmt->fetch();

        if (!$session) {
            throw new RuntimeException('Demo payment session not found or not eligible for demo simulation.');
        }

        if ($session['status'] !== 'pending') {
            throw new RuntimeException('Duplicate payment blocked: This demo payment session is already marked as "' . strtoupper($session['status']) . '".');
        }

        $orderId = (int)$session['order_id'];
        $existingPayChk = $pdo->prepare("SELECT id, status FROM payments WHERE order_id = ? LIMIT 1 FOR UPDATE");
        $existingPayChk->execute([$orderId]);
        if ($existingPayChk->fetch()) {
            throw new RuntimeException('Duplicate payment blocked: A payment record already exists for this order.');
        }

        $itemsStmt = $pdo->prepare("
            SELECT oi.*, b.author_id, b.title, a.pen_name AS author_name
            FROM order_items oi
            INNER JOIN books b ON b.id = oi.book_id
            INNER JOIN authors a ON a.id = b.author_id
            WHERE oi.order_id = ?
            FOR UPDATE
        ");
        $itemsStmt->execute([$orderId]);
        $orderItems = $itemsStmt->fetchAll();

        if (!$orderItems) {
            throw new RuntimeException('Order items could not be found.');
        }

        if ($outcome === 'success') {
            $txnId = 'DEMO_TXN_' . date('YmdHis') . '_' . strtoupper(bin2hex(random_bytes(3)));
            $gatewayOrderId = 'DEMO_ORD_' . $session['order_number'];

            // 1. Verify item totals match order total before saving allocations
            $computedSum = 0.0;
            $hasPhysical = false;
            $hasEbook = false;
            $primaryAuthorId = (int)$orderItems[0]['author_id'];

            foreach ($orderItems as $it) {
                $computedSum += (float)$it['subtotal'];
                if ($it['format_type'] === 'physical') {
                    $hasPhysical = true;
                } else {
                    $hasEbook = true;
                }
            }
            if (abs($computedSum - (float)$session['amount']) > 0.01) {
                throw new RuntimeException('Order item allocation total mismatch detected.');
            }

            // 2. Insert simulated payment record
            $payStmt = $pdo->prepare("
                INSERT INTO payments (
                    order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id,
                    utr_number, screenshot_path, screenshot_sha256, screenshot_dhash,
                    amount, currency, payment_method, is_demo, payment_mode,
                    ocr_utr_matched, ocr_amount_matched, is_suspicious,
                    verification_status, verified_by, verified_at, verification_remarks,
                    submitted_at, status, gateway_response, paid_at
                ) VALUES (?, ?, ?, 'demo_mode', ?, ?, NULL, NULL, NULL, NULL, ?, ?, ?, 1, 'demo', 0, 0, 0, 'verified', ?, NOW(), ?, NOW(), 'success', ?, NOW())
            ");
            $payStmt->execute([
                $orderId,
                $primaryAuthorId,
                $customerUserId,
                $gatewayOrderId,
                $txnId,
                $session['amount'],
                $session['currency'],
                $paymentMethod,
                $customerUserId,
                'DEMO MODE: Simulated successful payment (no real money transferred).',
                json_encode([
                    'mode'           => 'demo',
                    'simulated'      => true,
                    'status'         => 'PAID (DEMO)',
                    'transaction_id' => $txnId,
                    'note'           => 'No real money transferred. Cashfree live gateway not invoked.',
                ]),
            ]);
            $paymentId = (int)$pdo->lastInsertId();

            // 3. Mark demo session & order PAID (DEMO)
            $pdo->prepare("
                UPDATE demo_payment_sessions
                SET status = 'paid', transaction_id = ?, completed_at = NOW()
                WHERE id = ? AND status = 'pending'
            ")->execute([$txnId, $session['id']]);

            $targetOrderStatus = $hasPhysical ? 'processing' : 'completed';
            $pdo->prepare("
                UPDATE orders
                SET payment_status = 'paid', order_status = ?
                WHERE id = ? AND is_demo = 1
            ")->execute([$targetOrderStatus, $orderId]);

            // 4. Unlock eBooks (idempotently) and create separate author-wise allocation records (0% commission)
            $unlockStmt = $pdo->prepare("
                UPDATE order_items
                SET ebook_access = CASE WHEN format_type = 'ebook' AND ebook_access = 'locked' THEN 'unlocked' ELSE ebook_access END,
                    author_approval_status = 'approved',
                    author_reviewed_at = COALESCE(author_reviewed_at, NOW()),
                    author_remarks = 'DEMO PAYMENT: Simulated payment successful'
                WHERE id = ?
            ");
            $allocInsert = $pdo->prepare("
                INSERT INTO author_payment_allocations (
                    order_id, order_item_id, payment_id, author_id, book_id,
                    gross_amount, platform_commission, allocated_amount, is_demo, settlement_status
                ) VALUES (?, ?, ?, ?, ?, ?, 0.00, ?, 1, 'pending')
            ");

            $allocatedCheck = 0.0;
            foreach ($orderItems as $it) {
                $unlockStmt->execute([$it['id']]);
                $itemAmt = round((float)$it['subtotal'], 2);
                $allocInsert->execute([
                    $orderId,
                    $it['id'],
                    $paymentId,
                    $it['author_id'],
                    $it['book_id'],
                    $itemAmt,
                    $itemAmt,
                ]);
                $allocatedCheck += $itemAmt;
            }
            if (abs($allocatedCheck - (float)$session['amount']) > 0.01) {
                throw new RuntimeException('Total author allocation does not match order total.');
            }

            log_payment_audit(
                $pdo,
                $paymentId,
                $orderId,
                $customerUserId,
                'customer',
                'demo_payment_success',
                'DEMO Payment ' . $txnId . ' succeeded for Order ' . $session['order_number'] . ' (' . format_price($session['amount']) . '). Allocated across ' . count($orderItems) . ' item(s).'
            );

            create_booknest_notification(
                $pdo,
                $customerUserId,
                $orderId,
                null,
                'order_accepted',
                'Demo Payment Successful — Order #' . $session['order_number'],
                'Simulated payment (' . $txnId . ') completed for ' . format_price($session['amount']) . '. ' . ($hasEbook ? 'Your eBooks are unlocked in Purchased eBooks. ' : '') . ($hasPhysical ? 'Physical items are queued for dispatch.' : '')
            );

            $pdo->commit();
            return [
                'outcome'        => 'success',
                'transaction_id' => $txnId,
                'payment_id'     => $paymentId,
                'order_id'       => $orderId,
                'order_number'   => $session['order_number'],
            ];
        }

        // Handle Failed or Cancelled simulation
        $isCancelled = ($outcome === 'cancel');
        $sessionStatus = $isCancelled ? 'cancelled' : 'failed';
        $txnId = ($isCancelled ? 'DEMO_CANC_' : 'DEMO_FAIL_') . date('YmdHis') . '_' . strtoupper(bin2hex(random_bytes(3)));

        $payStmt = $pdo->prepare("
            INSERT INTO payments (
                order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id,
                amount, currency, payment_method, is_demo, payment_mode,
                verification_status, verified_by, verified_at, verification_remarks,
                submitted_at, status, gateway_response
            ) VALUES (?, ?, ?, 'demo_mode', ?, ?, ?, ?, ?, 1, 'demo', 'rejected', ?, NOW(), ?, NOW(), 'failed', ?)
        ");
        $payStmt->execute([
            $orderId,
            (int)$orderItems[0]['author_id'],
            $customerUserId,
            'DEMO_ORD_' . $session['order_number'],
            $txnId,
            $session['amount'],
            $session['currency'],
            $paymentMethod,
            $customerUserId,
            $isCancelled ? 'DEMO MODE: Payment cancelled by user.' : 'DEMO MODE: Simulated payment failure triggered.',
            json_encode([
                'mode'           => 'demo',
                'simulated'      => true,
                'status'         => strtoupper($sessionStatus),
                'transaction_id' => $txnId,
            ]),
        ]);
        $paymentId = (int)$pdo->lastInsertId();

        $pdo->prepare("
            UPDATE demo_payment_sessions
            SET status = ?, transaction_id = ?, completed_at = NOW()
            WHERE id = ? AND status = 'pending'
        ")->execute([$sessionStatus, $txnId, $session['id']]);

        $pdo->prepare("
            UPDATE orders
            SET payment_status = 'failed', order_status = 'cancelled'
            WHERE id = ? AND is_demo = 1
        ")->execute([$orderId]);

        // Keep eBooks locked and restore any reserved physical stock
        $stockRestore = $pdo->prepare("UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?");
        foreach ($orderItems as $it) {
            if ($it['format_type'] === 'physical') {
                $stockRestore->execute([(int)$it['quantity'], $it['book_id']]);
            } else {
                $pdo->prepare("UPDATE order_items SET ebook_access = 'locked' WHERE id = ?")->execute([$it['id']]);
            }
        }

        log_payment_audit(
            $pdo,
            $paymentId,
            $orderId,
            $customerUserId,
            'customer',
            $isCancelled ? 'demo_payment_cancelled' : 'demo_payment_failed',
            'DEMO Payment ' . $txnId . ' marked ' . $sessionStatus . ' for Order ' . $session['order_number'] . '. No eBooks unlocked and no author allocations created.'
        );

        $pdo->commit();
        return [
            'outcome'        => $sessionStatus,
            'transaction_id' => $txnId,
            'payment_id'     => $paymentId,
            'order_id'       => $orderId,
            'order_number'   => $session['order_number'],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Author Demo Earnings Summary, Transaction History & Withdrawal Requests.
 */
function demo_get_author_summary(PDO $pdo, int $authorId): array
{
    $aggStmt = $pdo->prepare("
        SELECT COALESCE(SUM(allocated_amount), 0) AS total_allocated,
               COALESCE(SUM(CASE WHEN settlement_status = 'pending' THEN allocated_amount ELSE 0 END), 0) AS pending_settlement,
               COALESCE(SUM(CASE WHEN settlement_status = 'settled' THEN allocated_amount ELSE 0 END), 0) AS settled_amount,
               COUNT(*) AS total_demo_items
        FROM author_payment_allocations
        WHERE author_id = ? AND is_demo = 1
    ");
    $aggStmt->execute([$authorId]);
    $stats = $aggStmt->fetch() ?: [
        'total_allocated'    => 0,
        'pending_settlement' => 0,
        'settled_amount'     => 0,
        'total_demo_items'   => 0,
    ];

    $pendingReqStmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM demo_withdrawal_requests
        WHERE author_id = ? AND status = 'pending' AND is_demo = 1
    ");
    $pendingReqStmt->execute([$authorId]);
    $requestedPending = (float)$pendingReqStmt->fetchColumn();

    $availableToRequest = max(0.0, round((float)$stats['pending_settlement'] - $requestedPending, 2));

    $txStmt = $pdo->prepare("
        SELECT apa.*, o.order_number, o.created_at AS order_date, o.payment_status, o.order_status,
               u.name AS customer_name, u.email AS customer_email,
               b.title AS book_title, oi.format_type, oi.quantity,
               p.transaction_id, p.payment_method, p.status AS pay_status
        FROM author_payment_allocations apa
        INNER JOIN orders o ON o.id = apa.order_id
        INNER JOIN users u ON u.id = o.user_id
        INNER JOIN order_items oi ON oi.id = apa.order_item_id
        INNER JOIN books b ON b.id = apa.book_id
        LEFT JOIN payments p ON p.id = apa.payment_id
        WHERE apa.author_id = ? AND apa.is_demo = 1
        ORDER BY apa.created_at DESC
    ");
    $txStmt->execute([$authorId]);
    $transactions = $txStmt->fetchAll();

    $wdStmt = $pdo->prepare("
        SELECT dwr.*, u.name AS reviewer_name
        FROM demo_withdrawal_requests dwr
        LEFT JOIN users u ON u.id = dwr.reviewed_by
        WHERE dwr.author_id = ? AND dwr.is_demo = 1
        ORDER BY dwr.created_at DESC
    ");
    $wdStmt->execute([$authorId]);
    $withdrawals = $wdStmt->fetchAll();

    return [
        'total_allocated'      => (float)$stats['total_allocated'],
        'pending_settlement'   => (float)$stats['pending_settlement'],
        'settled_amount'       => (float)$stats['settled_amount'],
        'requested_pending'    => $requestedPending,
        'available_to_request' => $availableToRequest,
        'total_demo_items'     => (int)$stats['total_demo_items'],
        'transactions'         => $transactions,
        'withdrawals'          => $withdrawals,
    ];
}

/**
 * Author submits a simulated demo withdrawal request for their available pending demo earnings.
 */
function demo_request_author_withdrawal(PDO $pdo, int $authorId, string $note = ''): array
{
    $pdo->beginTransaction();
    try {
        $pendingAllocStmt = $pdo->prepare("
            SELECT COALESCE(SUM(allocated_amount), 0)
            FROM author_payment_allocations
            WHERE author_id = ? AND is_demo = 1 AND settlement_status = 'pending'
            FOR UPDATE
        ");
        $pendingAllocStmt->execute([$authorId]);
        $pendingTotal = (float)$pendingAllocStmt->fetchColumn();

        $pendingReqStmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM demo_withdrawal_requests
            WHERE author_id = ? AND is_demo = 1 AND status = 'pending'
            FOR UPDATE
        ");
        $pendingReqStmt->execute([$authorId]);
        $alreadyRequested = (float)$pendingReqStmt->fetchColumn();

        $requestAmount = round($pendingTotal - $alreadyRequested, 2);
        if ($requestAmount <= 0) {
            throw new RuntimeException('No available pending demo settlement balance to request withdrawal.');
        }

        $ref = 'DEMO-WD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $ins = $pdo->prepare("
            INSERT INTO demo_withdrawal_requests (request_ref, author_id, amount, payout_note, status, is_demo)
            VALUES (?, ?, ?, ?, 'pending', 1)
        ");
        $ins->execute([
            $ref,
            $authorId,
            $requestAmount,
            trim($note) !== '' ? trim($note) : 'Simulated Author Demo Withdrawal Request (no real bank transfer)',
        ]);

        $pdo->commit();
        return [
            'request_ref' => $ref,
            'amount'      => $requestAmount,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Admin reviews (approves or rejects) a demo withdrawal request.
 */
function demo_review_withdrawal(PDO $pdo, int $withdrawalId, int $adminUserId, string $decision, string $remarks = ''): void
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        throw new InvalidArgumentException('Invalid review decision.');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM demo_withdrawal_requests WHERE id = ? AND is_demo = 1 FOR UPDATE");
        $stmt->execute([$withdrawalId]);
        $wd = $stmt->fetch();

        if (!$wd) {
            throw new RuntimeException('Demo withdrawal request not found.');
        }
        if ($wd['status'] !== 'pending') {
            throw new RuntimeException('This demo withdrawal request has already been reviewed.');
        }

        $pdo->prepare("
            UPDATE demo_withdrawal_requests
            SET status = ?, reviewed_by = ?, reviewed_at = NOW(), admin_remarks = ?
            WHERE id = ?
        ")->execute([
            $decision,
            $adminUserId,
            trim($remarks) !== '' ? trim($remarks) : ($decision === 'approved' ? 'Demo settlement approved by Admin (simulated).' : 'Demo withdrawal rejected by Admin.'),
            $withdrawalId,
        ]);

        if ($decision === 'approved') {
            // Settle matching pending allocations up to the requested amount in chronological order
            $allocStmt = $pdo->prepare("
                SELECT id, allocated_amount
                FROM author_payment_allocations
                WHERE author_id = ? AND is_demo = 1 AND settlement_status = 'pending'
                ORDER BY id ASC
                FOR UPDATE
            ");
            $allocStmt->execute([$wd['author_id']]);
            $rows = $allocStmt->fetchAll();

            $remaining = (float)$wd['amount'];
            $updAlloc = $pdo->prepare("
                UPDATE author_payment_allocations
                SET settlement_status = 'settled', withdrawal_id = ?
                WHERE id = ?
            ");
            foreach ($rows as $r) {
                if ($remaining + 0.01 >= (float)$r['allocated_amount']) {
                    $updAlloc->execute([$withdrawalId, $r['id']]);
                    $remaining -= (float)$r['allocated_amount'];
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Admin Demo Payment Management overview stats and tables.
 */
function demo_get_admin_overview(PDO $pdo): array
{
    $totalDemoOrders = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE is_demo = 1")->fetchColumn();
    $successPayments = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE is_demo = 1 AND status = 'success'")->fetchColumn();
    $failedPayments  = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE is_demo = 1 AND status = 'failed'")->fetchColumn();
    $totalDemoSales  = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE is_demo = 1 AND status = 'success'")->fetchColumn();

    $authorAllocSummary = $pdo->query("
        SELECT a.id AS author_id, a.pen_name AS author_name, u.email AS author_email,
               COALESCE(SUM(apa.allocated_amount), 0) AS total_allocated,
               COALESCE(SUM(CASE WHEN apa.settlement_status = 'pending' THEN apa.allocated_amount ELSE 0 END), 0) AS pending_amount,
               COALESCE(SUM(CASE WHEN apa.settlement_status = 'settled' THEN apa.allocated_amount ELSE 0 END), 0) AS settled_amount,
               COUNT(apa.id) AS items_count
        FROM author_payment_allocations apa
        INNER JOIN authors a ON a.id = apa.author_id
        INNER JOIN users u ON u.id = a.user_id
        WHERE apa.is_demo = 1
        GROUP BY a.id
        ORDER BY total_allocated DESC
    ")->fetchAll();

    $withdrawals = $pdo->query("
        SELECT dwr.*, a.pen_name AS author_name, u.email AS author_email, rev.name AS reviewer_name
        FROM demo_withdrawal_requests dwr
        INNER JOIN authors a ON a.id = dwr.author_id
        INNER JOIN users u ON u.id = a.user_id
        LEFT JOIN users rev ON rev.id = dwr.reviewed_by
        WHERE dwr.is_demo = 1
        ORDER BY FIELD(dwr.status, 'pending', 'approved', 'rejected'), dwr.created_at DESC
    ")->fetchAll();

    $transactions = $pdo->query("
        SELECT o.id AS order_id, o.order_number, o.total_amount, o.payment_status, o.order_status, o.created_at,
               u.name AS customer_name, u.email AS customer_email,
               s.session_token, s.status AS session_status, s.payment_method,
               p.transaction_id, p.status AS pay_status, p.paid_at,
               GROUP_CONCAT(CONCAT(b.title, ' (', a.pen_name, ': ₹', FORMAT(apa.allocated_amount, 2), ')') SEPARATOR ' | ') AS author_breakdown
        FROM orders o
        INNER JOIN users u ON u.id = o.user_id
        LEFT JOIN demo_payment_sessions s ON s.order_id = o.id
        LEFT JOIN payments p ON p.order_id = o.id AND p.is_demo = 1
        LEFT JOIN author_payment_allocations apa ON apa.order_id = o.id AND apa.is_demo = 1
        LEFT JOIN books b ON b.id = apa.book_id
        LEFT JOIN authors a ON a.id = apa.author_id
        WHERE o.is_demo = 1
        GROUP BY o.id
        ORDER BY o.created_at DESC
    ")->fetchAll();

    return [
        'total_demo_orders' => $totalDemoOrders,
        'successful_count'  => $successPayments,
        'failed_count'      => $failedPayments,
        'total_demo_sales'  => $totalDemoSales,
        'author_allocs'     => $authorAllocSummary,
        'withdrawals'       => $withdrawals,
        'transactions'      => $transactions,
    ];
}

/**
 * Reset all simulated demo transactions/orders/sessions/allocations/withdrawals
 * cleanly for repeat presentations, without touching manual/real orders or books.
 */
function demo_reset_transactions(PDO $pdo, int $adminUserId): int
{
    $pdo->beginTransaction();
    try {
        // Restore inventory for any paid/pending demo physical items before removing demo orders
        $restoreStmt = $pdo->query("
            SELECT oi.book_id, SUM(oi.quantity) AS qty
            FROM order_items oi
            INNER JOIN orders o ON o.id = oi.order_id
            WHERE o.is_demo = 1 AND oi.format_type = 'physical' AND o.order_status != 'cancelled'
            GROUP BY oi.book_id
        ");
        $invRestore = $pdo->prepare("UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?");
        foreach ($restoreStmt->fetchAll() as $r) {
            $invRestore->execute([(int)$r['qty'], $r['book_id']]);
        }

        $pdo->exec("DELETE FROM demo_withdrawal_requests WHERE is_demo = 1");
        $pdo->exec("DELETE FROM author_payment_allocations WHERE is_demo = 1");
        $pdo->exec("DELETE FROM demo_payment_sessions WHERE gateway_mode = 'demo'");
        $pdo->exec("DELETE FROM payments WHERE is_demo = 1");

        $delOrders = $pdo->exec("DELETE FROM orders WHERE is_demo = 1");

        $pdo->commit();
        return (int)$delOrders;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ==========================================================================
   2. CASHFREE SANDBOX PAYMENT SERVICE (MODULAR STUB — ISOLATED)
   ========================================================================== */

function cashfree_sandbox_create_order(string $orderNumber, float $amountInInr, array $customer): array
{
    if (CASHFREE_SANDBOX_APP_ID === '' || CASHFREE_SANDBOX_SECRET_KEY === '') {
        throw new RuntimeException('Cashfree Sandbox credentials are not configured. Set CASHFREE_SANDBOX_APP_ID and CASHFREE_SANDBOX_SECRET_KEY or use Demo Mode.');
    }

    // Integration point for Cashfree PG Sandbox Orders API:
    // POST CASHFREE_SANDBOX_BASE_URL . '/orders' with headers x-client-id, x-client-secret, x-api-version: 2023-08-01
    return [
        'mode'             => 'cashfree_sandbox',
        'endpoint'         => CASHFREE_SANDBOX_BASE_URL . '/orders',
        'order_id'         => $orderNumber,
        'order_amount'     => $amountInInr,
        'order_currency'   => CURRENCY_CODE,
        'customer_details' => $customer,
    ];
}

function cashfree_sandbox_verify_webhook_signature(string $rawBody, string $timestamp, string $signature): bool
{
    if (CASHFREE_SANDBOX_SECRET_KEY === '' || $signature === '') {
        return false;
    }
    $expected = base64_encode(hash_hmac('sha256', $timestamp . $rawBody, CASHFREE_SANDBOX_SECRET_KEY, true));
    return hash_equals($expected, $signature);
}

/* ==========================================================================
   3. CASHFREE PRODUCTION PAYMENT SERVICE (COMPLETELY ISOLATED)
   ========================================================================== */

function cashfree_production_create_order(string $orderNumber, float $amountInInr, array $customer): array
{
    if (BOOKNEST_PAYMENT_MODE !== 'cashfree_production' || CASHFREE_PROD_APP_ID === '' || CASHFREE_PROD_SECRET_KEY === '') {
        throw new RuntimeException('Cashfree Production is disabled or missing live credentials. Demo logic never activates production.');
    }

    // Integration point for Cashfree PG Production Orders API:
    // POST CASHFREE_PROD_BASE_URL . '/orders'
    return [
        'mode'             => 'cashfree_production',
        'endpoint'         => CASHFREE_PROD_BASE_URL . '/orders',
        'order_id'         => $orderNumber,
        'order_amount'     => $amountInInr,
        'order_currency'   => CURRENCY_CODE,
        'customer_details' => $customer,
    ];
}

function cashfree_production_verify_webhook_signature(string $rawBody, string $timestamp, string $signature): bool
{
    if (BOOKNEST_PAYMENT_MODE !== 'cashfree_production' || CASHFREE_PROD_SECRET_KEY === '' || $signature === '') {
        return false;
    }
    $expected = base64_encode(hash_hmac('sha256', $timestamp . $rawBody, CASHFREE_PROD_SECRET_KEY, true));
    return hash_equals($expected, $signature);
}
