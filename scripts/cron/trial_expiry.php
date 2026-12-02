<?php
declare(strict_types=1);

/**
 * Lock tenants whose trial ended without an active subscription.
 * Cron: 0 * * * * php /path/to/scripts/cron/trial_expiry.php
 */

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

use DiMaria\Database;

$pdo = Database::pdo();
$stmt = $pdo->query(
    "SELECT id, name, trial_ends_at FROM tenants
     WHERE status = 'trial' AND trial_ends_at IS NOT NULL AND trial_ends_at < CURRENT_TIMESTAMP"
);
$rows = $stmt->fetchAll();
$upd = $pdo->prepare("UPDATE tenants SET status = 'locked', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
foreach ($rows as $row) {
    $upd->execute([(int) $row['id']]);
    echo "Locked tenant #{$row['id']} {$row['name']}\n";
}
echo 'Done. Locked ' . count($rows) . " tenant(s)\n";
