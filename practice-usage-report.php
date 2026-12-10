<?php
/** Backward-compatible redirect after consolidation into Overview + Practices. */
require_once __DIR__ . '/api/session.php';
if (empty($_SESSION['db_user_id'])) { header('Location: login.php'); exit; }
$query = $_SERVER['QUERY_STRING'] ?? '';
// Preserve the most meaningful legacy sort/filter intent where possible.
$target = 'admin-practices.php?sort=storage&dir=desc';
if (strpos($query, 'demo=only') !== false) $target = 'admin-practices.php';
header('Location: ' . $target, true, 302);
exit;
