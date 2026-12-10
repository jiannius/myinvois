<?php

/**
 * The other session of MySqlSubmissionLockTest, in its own process so it can hold row locks
 * while the test blocks on them. Plain PDO: it locks the first parent's row, says "locked",
 * waits a second, then either marks that row held (HOLD=1) or goes on to lock a second row.
 */

[, $first, $second, $expiresAt] = $argv + [null, '', '', ''];

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3306', getenv('DB_DATABASE')),
    getenv('DB_USERNAME') ?: 'root',
    getenv('DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$lock = $pdo->prepare('select * from myinvois_submission_locks where parent_type = ? and parent_id = ? and is_preprod = 0 for update');
$type = 'Jiannius\\Myinvois\\Tests\\Fixtures\\Order';

try {
    $pdo->beginTransaction();
    $lock->execute([$type, $first]);
    $lock->fetchAll();

    fwrite(STDOUT, "locked\n");
    usleep(1_000_000);

    if ($second !== '') {
        $lock->execute([$type, $second]);
        $lock->fetchAll();
    }

    if ($expiresAt !== '') {
        $pdo->prepare("update myinvois_submission_locks set owner = 'other-session', expires_at = ?, released_at = null where parent_type = ? and parent_id = ? and is_preprod = 0")
            ->execute([$expiresAt, $type, $first]);
    }

    $pdo->commit();
    fwrite(STDOUT, "ok\n");
}
catch (PDOException $e) {
    fwrite(STDOUT, 'error '.($e->errorInfo[1] ?? $e->getCode())."\n");
}
