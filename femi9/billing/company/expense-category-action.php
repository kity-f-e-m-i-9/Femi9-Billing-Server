<?php
/**
 * Expense Tracker — add / rename / delete an expense category
 */

declare(strict_types=1);

header("X-Frame-Options: SAMEORIGIN");
header("X-Content-Type-Options: nosniff");
header("Content-Type: application/json; charset=utf-8");

error_reporting(E_ALL);
ini_set('display_errors', '0'); // must be set before checksession.php — its ini_set('session.gc_maxlifetime', ...)
                                 // call warns (harmlessly) because we already started the session above it, and
                                 // with display_errors on (as live's php.ini has it), that warning text gets
                                 // printed before our JSON, breaking every AJAX caller's response parsing
ini_set('log_errors', '1');

session_name('femi9_company_sess');
session_start();

require_once("checksession.php"); require_once("include/PermissionCheck.php"); requirePermission('report');
require_once("config.php");

if (empty($_SESSION['LOGIN_USER_ID'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit;
}

if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== ($_SESSION['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Invalid security token']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$action = $_POST['action'] ?? '';

$db_conn->query("
    CREATE TABLE IF NOT EXISTS expense_categories (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        color VARCHAR(7) NOT NULL DEFAULT '#667eea',
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY idx_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$cat_color_cols = $db_conn->query("SHOW COLUMNS FROM expense_categories LIKE 'color'");
if ($cat_color_cols && $cat_color_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_categories ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT '#667eea' AFTER name");
}
$cat_sort_cols = $db_conn->query("SHOW COLUMNS FROM expense_categories LIKE 'sort_order'");
if ($cat_sort_cols && $cat_sort_cols->num_rows === 0) {
    $db_conn->query("ALTER TABLE expense_categories ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER color");
}

function validate_hex_color(string $color): string {
    return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#667eea';
}

if ($action === 'add') {
    $name = trim((string)($_POST['name'] ?? ''));
    $color = validate_hex_color(trim((string)($_POST['color'] ?? '#667eea')));
    if ($name === '') {
        echo json_encode(['success' => false, 'message' => 'Category name is required']);
        exit;
    }
    if (mb_strlen($name) > 100) {
        $name = mb_substr($name, 0, 100);
    }

    $stmt = $db_conn->prepare("SELECT id, name, color FROM expense_categories WHERE name = ?");
    $stmt->bind_param("s", $name);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($existing) {
        echo json_encode(['success' => true, 'id' => (int)$existing['id'], 'name' => $existing['name'], 'color' => $existing['color']]);
        exit;
    }

    $max_sort = $db_conn->query("SELECT COALESCE(MAX(sort_order), 0) + 1 AS next_sort FROM expense_categories")->fetch_assoc();
    $sort_order = (int)$max_sort['next_sort'];

    $ins = $db_conn->prepare("INSERT INTO expense_categories (name, color, sort_order) VALUES (?, ?, ?)");
    $ins->bind_param("ssi", $name, $color, $sort_order);
    if ($ins->execute()) {
        echo json_encode(['success' => true, 'id' => $ins->insert_id, 'name' => $name, 'color' => $color]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to add category']);
    }
    $ins->close();
    exit;
}

if ($action === 'rename') {
    $id = (int)($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $color = validate_hex_color(trim((string)($_POST['color'] ?? '#667eea')));
    if ($id <= 0 || $name === '') {
        echo json_encode(['success' => false, 'message' => 'Invalid category or name']);
        exit;
    }
    if (mb_strlen($name) > 100) {
        $name = mb_substr($name, 0, 100);
    }

    $upd = $db_conn->prepare("UPDATE expense_categories SET name = ?, color = ? WHERE id = ?");
    $upd->bind_param("ssi", $name, $color, $id);
    if ($upd->execute()) {
        echo json_encode(['success' => true, 'id' => $id, 'name' => $name, 'color' => $color]);
    } else {
        echo json_encode(['success' => false, 'message' => 'A category with that name already exists']);
    }
    $upd->close();
    exit;
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid category']);
        exit;
    }

    $del = $db_conn->prepare("DELETE FROM expense_categories WHERE id = ?");
    $del->bind_param("i", $id);
    if ($del->execute()) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to delete category']);
    }
    $del->close();
    exit;
}

if ($action === 'reorder') {
    $ids = $_POST['ids'] ?? [];
    if (!is_array($ids) || empty($ids)) {
        echo json_encode(['success' => false, 'message' => 'Invalid order list']);
        exit;
    }

    $upd = $db_conn->prepare("UPDATE expense_categories SET sort_order = ? WHERE id = ?");
    $sort = 0;
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id <= 0) continue;
        $upd->bind_param("ii", $sort, $id);
        $upd->execute();
        $sort++;
    }
    $upd->close();
    echo json_encode(['success' => true]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action']);
