<?php

/**
 * The other session of MySqlSubmissionLockTest, in its own process so it can hold row locks
 * while the test blocks on them. Plain PDO: it locks the first parent's row, says "locked",
 * waits a second, then marks that row held and/or goes on to lock a second row.
 */

[, $first, $second, $expiresAt, $sent] = $argv + [null, '', '', '', ''];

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

    // SENT=1: a whole send as the lock table sees it, creating the row if there is none
    if ($sent !== '') {
        $pdo->prepare(
            "insert into myinvois_submission_locks (parent_type, parent_id, is_preprod, owner, claimed_at, released_at)
             values (?, ?, 0, 'other-session', now(), now())
             on duplicate key update owner = values(owner), claimed_at = values(claimed_at), released_at = values(released_at)"
        )->execute([$type, $first]);
    }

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
