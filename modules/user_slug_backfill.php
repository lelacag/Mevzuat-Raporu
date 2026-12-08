<?php

function verify_user_slug_backfill_schema(PDO $pdo): void {
    $indexes = $pdo->query('SHOW INDEX FROM users')->fetchAll(PDO::FETCH_ASSOC);
    $unique = [];
    foreach ($indexes as $index) {
        if ((int)$index['Non_unique'] === 0) {
            $unique[$index['Key_name']][] = $index['Column_name'];
        }
    }
    if (!in_array(['slug'], $unique, true)) {
        throw new RuntimeException('users.slug must have a single-column unique index before backfill');
    }
    $column = $pdo->query("SHOW FULL COLUMNS FROM users WHERE Field = 'slug'")->fetch(PDO::FETCH_ASSOC);
    if (!$column || !str_ends_with(strtolower((string)$column['Collation']), '_ci')) {
        throw new RuntimeException('users.slug must use a case-insensitive collation before backfill');
    }
}

/**
 * Fill missing slugs without changing existing slugs. The caller must verify
 * that users.slug has a single-column unique index before calling this.
 */
function backfill_user_slugs(PDO $pdo, callable $generateSlug): array {
    if ($pdo->inTransaction()) {
        throw new LogicException('Slug backfill requires its own transaction');
    }

    $assigned = 0;
    $collisions = 0;
    $lastId = 0;
    $pdo->beginTransaction();
    try {
        $page = $pdo->prepare(
            "SELECT id, username FROM users WHERE id > ? AND (slug IS NULL OR slug = '') ORDER BY id LIMIT 200"
        );
        $update = $pdo->prepare("UPDATE users SET slug = ? WHERE id = ? AND (slug IS NULL OR slug = '')");
        do {
            $page->execute([$lastId]);
            $users = $page->fetchAll(PDO::FETCH_ASSOC);
            foreach ($users as $user) {
                $id = (int)$user['id'];
                $lastId = $id;
                $base = $generateSlug($user['username']);
                if (!is_string($base) || $base === '') {
                    throw new UnexpectedValueException('Slug generator returned an empty slug');
                }

                for ($attempt = 0; $attempt < 100; $attempt++) {
                    $suffix = $attempt === 0 ? '' : '-' . $id . ($attempt === 1 ? '' : '-' . $attempt);
                    $slug = substr($base, 0, 255 - strlen($suffix)) . $suffix;
                    try {
                        $update->execute([$slug, $id]);
                        $assigned += $update->rowCount();
                        break;
                    } catch (PDOException $e) {
                        $driverCode = (int)($e->errorInfo[1] ?? 0);
                        $sqliteDuplicate = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                            && $driverCode === 19
                            && str_contains($e->getMessage(), 'users.slug');
                        if ($driverCode !== 1062 && !$sqliteDuplicate) {
                            throw $e;
                        }
                        $update->closeCursor();
                        $collisions++;
                        if ($attempt === 99) {
                            throw new RuntimeException('Unable to allocate a unique user slug', 0, $e);
                        }
                    }
                }
            }
        } while (count($users) === 200);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['assigned' => $assigned, 'collisions' => $collisions];
}
