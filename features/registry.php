<?php
/**
 * Local feature registry for SIMAD.
 *
 * This is the authoritative list of feature identities that SIMAD knows
 * about. It is sent to Superadmin as a signed manifest. Identity = code.
 * Labels may change; codes must never be reused or deleted.
 */

require_once __DIR__ . '/../config/feature_manifest.php';

if (!function_exists('simad_feature_registry_schema')) {
    function simad_feature_registry_schema(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tb_feature_registry (
                id INT AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(120) NOT NULL,
                name VARCHAR(180) NOT NULL,
                description TEXT NULL,
                category VARCHAR(80) NULL,
                module VARCHAR(120) NULL,
                group_name VARCHAR(120) NULL,
                version VARCHAR(30) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                first_seen_at DATETIME NULL,
                last_seen_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_feature_code (code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        try {
            $pdo->query('SELECT group_name FROM tb_feature_registry LIMIT 1');
        } catch (PDOException $e) {
            $pdo->exec('ALTER TABLE tb_feature_registry ADD COLUMN group_name VARCHAR(120) NULL AFTER module');
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tb_feature_registry_meta (
                meta_key VARCHAR(80) NOT NULL PRIMARY KEY,
                meta_value VARCHAR(255) NULL,
                updated_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("UPDATE tb_feature_registry SET group_name = category WHERE group_name IS NULL OR group_name = ''");
    }
}

if (!function_exists('simad_feature_registry_meta_get')) {
    function simad_feature_registry_meta_get(PDO $pdo, string $key): ?string
    {
        try {
            $stmt = $pdo->prepare('SELECT meta_value FROM tb_feature_registry_meta WHERE meta_key = ? LIMIT 1');
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            return $value === false ? null : (string) $value;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('simad_feature_registry_meta_set')) {
    function simad_feature_registry_meta_set(PDO $pdo, string $key, string $value): void
    {
        $stmt = $pdo->prepare('INSERT INTO tb_feature_registry_meta (meta_key, meta_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = VALUES(updated_at)');
        $stmt->execute([$key, $value]);
    }
}

if (!function_exists('simad_feature_canonical_manifest')) {
    function simad_feature_canonical_manifest(array $features): string
    {
        ksort($features);
        return json_encode($features, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
}

if (!function_exists('simad_feature_manifest_hash')) {
    function simad_feature_manifest_hash(): string
    {
        return hash('sha256', simad_feature_canonical_manifest(simad_feature_manifest()));
    }
}

if (!function_exists('simad_feature_registry_register')) {
    /**
     * Register or update one feature. Existing identity is preserved.
     */
    function simad_feature_registry_register(PDO $pdo, array $feature): bool
    {
        $code = strtolower(trim((string) ($feature['code'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,119}$/', $code)) {
            return false;
        }
        $name = trim((string) ($feature['name'] ?? '')) ?: $code;
        $stmt = $pdo->prepare("
            INSERT INTO tb_feature_registry (code, name, description, category, module, group_name, version, status, first_seen_at, last_seen_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'active', NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                description = VALUES(description),
                category = VALUES(category),
                module = VALUES(module),
                group_name = VALUES(group_name),
                version = VALUES(version),
                last_seen_at = VALUES(last_seen_at),
                updated_at = NOW()
        ");
        return $stmt->execute([
            $code,
            mb_substr($name, 0, 180),
            trim((string) ($feature['description'] ?? '')) ?: null,
            mb_substr(trim((string) ($feature['category'] ?? '')), 0, 80) ?: null,
            mb_substr(trim((string) ($feature['module'] ?? '')), 0, 120) ?: null,
            mb_substr(trim((string) ($feature['group'] ?? $feature['category'] ?? '')), 0, 120) ?: null,
            mb_substr(trim((string) ($feature['version'] ?? '')), 0, 30) ?: null,
        ]);
    }
}

if (!function_exists('simad_feature_registry_seed')) {
    /**
     * Seed the local registry from the code manifest. Safe to call repeatedly.
     * Codes that disappear from the manifest are NOT deleted (identity is stable).
     */
    function simad_feature_registry_seed(PDO $pdo, bool $force = false): void
    {
        $hash = simad_feature_manifest_hash();
        if (!$force && simad_feature_registry_meta_get($pdo, 'manifest_hash') === $hash) {
            return;
        }
        $manifest = simad_feature_manifest();
        if (count(array_filter($manifest, static fn(array $feature): bool => empty($feature['category']) || empty($feature['group']) || empty($feature['module']) || empty($feature['description']))) > 0) {
            throw new RuntimeException('Feature manifest metadata is incomplete.');
        }
        foreach ($manifest as $code => $feature) {
            $feature['code'] = $code;
            simad_feature_registry_register($pdo, $feature);
        }
        simad_feature_registry_meta_set($pdo, 'manifest_hash', $hash);
        simad_feature_registry_meta_set($pdo, 'manifest_seeded_at', date('Y-m-d H:i:s'));
    }
}

if (!function_exists('simad_feature_registry_all')) {
    function simad_feature_registry_all(PDO $pdo): array
    {
        // Pastikan tabel ada walau bootstrap database lama tidak dijalankan.
        simad_feature_registry_schema($pdo);
        return $pdo->query('SELECT * FROM tb_feature_registry ORDER BY category, module, code')->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('simad_feature_manifest_version')) {
    function simad_feature_manifest_version(PDO $pdo): string
    {
        $rows = $pdo->query('SELECT code, category, module, group_name FROM tb_feature_registry ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
        return substr(hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]'), 0, 16);
    }
}

if (!function_exists('simad_feature_manifest_payload')) {
    function simad_feature_manifest_payload(PDO $pdo): array
    {
        $features = [];
        $groups = [];
        $manifest = simad_feature_manifest();
        foreach (simad_feature_registry_all($pdo) as $row) {
            $group = trim((string) ($row['group_name'] ?? '')) ?: (trim((string) ($row['category'] ?? '')) ?: 'Lainnya');
            $features[] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'description' => $row['description'],
                'category' => $row['category'],
                'internal_only' => !empty($manifest[strtolower((string) $row['code'])]['internal_only']),
                'module' => $row['module'],
                'group' => $group,
                'version' => $row['version'],
                'status' => $row['status'],
            ];
            $groups[$group] = ($groups[$group] ?? 0) + 1;
        }
        return [
            'manifest_version' => simad_feature_manifest_version($pdo),
            'app_version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')),
            'generated_at' => date('c'),
            'groups' => array_map(
                static fn(string $name, int $count): array => ['name' => $name, 'feature_count' => $count],
                array_keys($groups),
                array_values($groups)
            ),
            'features' => $features,
        ];
    }
}
