<?php
/**
 * auto_cleanup.php
 *
 * Retention lifecycle:
 * 1) Active tables keep records for configured days.
 * 2) Expired active records are moved to data_archive.
 * 3) Archive records older than configured archive days are purged.
 * 4) Daily local backup snapshots are written to storage/local_backups.
 */

function runAutoCleanup(PDO $pdo): void {

    try {
        // Throttle: only run once per day using the settings table
        $last_run_stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'last_auto_cleanup'");
        $last_run_stmt->execute();
        $last_run = $last_run_stmt->fetchColumn();

        if ($last_run && strtotime($last_run) >= strtotime('today')) {
            return; // Already ran today
        }
    } catch (Exception $e) {
        // settings table may not exist yet; proceed anyway
    }

    try {
        $getSettingDays = function(string $key, int $default) use ($pdo): int {
            try {
                $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
                $stmt->execute([$key]);
                $val = $stmt->fetchColumn();
                $days = is_numeric($val) ? (int)$val : $default;
                return $days > 0 ? $days : $default;
            } catch (Exception $e) {
                return $default;
            }
        };

        $activityDays = $getSettingDays('retention_activity_log_days', 180);
        $attendanceDays = $getSettingDays('retention_attendance_days', 90);
        $walkinsDays = $getSettingDays('retention_walkins_days', 30);
        $ipAttemptDays = $getSettingDays('retention_ip_login_attempt_days', 180);
        $unverifiedDays = $getSettingDays('retention_unverified_member_days', 7);
        $archiveDays = $getSettingDays('retention_archive_days', 365);
        $coldBackupDays = $getSettingDays('retention_cold_backup_days', 1095);

        $pdo->beginTransaction();

        $archiveByCondition = function(
            string $tableName,
            string $whereSql,
            array $bind,
            string $eventExpr = 'CURRENT_TIMESTAMP',
            string $pkExpr = 'id::text'
        ) use ($pdo): void {
            $insertSql = "
                INSERT INTO data_archive (source_table, original_pk, payload, event_at, archived_at)
                SELECT ?, {$pkExpr}, to_jsonb(src), {$eventExpr}, CURRENT_TIMESTAMP
                FROM {$tableName} src
                WHERE {$whereSql}
            ";
            $stmtInsert = $pdo->prepare($insertSql);
            $stmtInsert->execute(array_merge([$tableName], $bind));

            $deleteSql = "DELETE FROM {$tableName} WHERE {$whereSql}";
            $stmtDelete = $pdo->prepare($deleteSql);
            $stmtDelete->execute($bind);
        };

        $archiveByCondition(
            'activity_log',
            "created_at < CURRENT_TIMESTAMP - (? || ' days')::interval",
            [(string)$activityDays],
            'created_at'
        );
        $archiveByCondition(
            'attendance',
            "attendance_date < (CURRENT_DATE - (? || ' days')::interval)",
            [(string)$attendanceDays],
            "COALESCE(attendance_date::timestamp, date)"
        );
        $archiveByCondition(
            'walk_ins',
            "visit_date < CURRENT_TIMESTAMP - (? || ' days')::interval",
            [(string)$walkinsDays],
            'visit_date'
        );
        $archiveByCondition(
            'ip_login_attempts',
            "COALESCE(updated_at, created_at, CURRENT_TIMESTAMP) < CURRENT_TIMESTAMP - (? || ' days')::interval",
            [(string)$ipAttemptDays],
            "COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)",
            'ip_address'
        );
        $archiveByCondition(
            'users',
            "role = 'member' AND (is_verified = FALSE OR is_verified IS NULL) AND created_at < CURRENT_TIMESTAMP - (? || ' days')::interval",
            [(string)$unverifiedDays],
            'created_at'
        );

        $deleteArchivedStmt = $pdo->prepare("
            DELETE FROM data_archive
            WHERE archived_at < CURRENT_TIMESTAMP - (? || ' days')::interval
        ");
        $deleteArchivedStmt->execute([(string)$archiveDays]);

        // Update last run timestamp in settings
        $pdo->prepare("
            INSERT INTO settings (setting_key, setting_value, updated_at)
            VALUES ('last_auto_cleanup', NOW()::text, NOW())
            ON CONFLICT (setting_key) DO UPDATE
                SET setting_value = NOW()::text,
                    updated_at    = NOW()
        ")->execute();

        $pdo->commit();

        $backupDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'local_backups';
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0775, true);
        }

        $today = date('Y-m-d');
        $todayFile = $backupDir . DIRECTORY_SEPARATOR . 'GymBackup ' . $today . '.json';
        if (!is_file($todayFile)) {
            $tables = [
                'users',
                'sales',
                'attendance',
                'activity_log',
                'walk_ins',
                'ip_login_attempts',
                'muscle_groups',
                'muscles',
                'exercises',
                'workout_plans',
                'workout_plan_exercises',
                'settings',
                'data_archive',
            ];
            $snapshot = [
                'date' => $today,
                'generated_at' => date('c'),
                'tables' => [],
            ];
            foreach ($tables as $tableName) {
                try {
                    $rows = $pdo->query("SELECT * FROM {$tableName}")->fetchAll(PDO::FETCH_ASSOC);
                } catch (Exception $e) {
                    $rows = [];
                }
                $snapshot['tables'][$tableName] = $rows;
            }
            $encoded = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            if ($encoded !== false) {
                @file_put_contents($todayFile, $encoded);
            }
        }

        $files = glob($backupDir . DIRECTORY_SEPARATOR . 'GymBackup *.json') ?: [];
        $cutoffTs = strtotime('-' . $coldBackupDays . ' days');
        foreach ($files as $filePath) {
            $base = basename($filePath);
            if (!preg_match('/^GymBackup (\d{4}-\d{2}-\d{2})\.json$/', $base, $m)) {
                continue;
            }
            $fileTs = strtotime($m[1] . ' 00:00:00');
            if ($fileTs !== false && $fileTs < $cutoffTs) {
                @unlink($filePath);
            }
        }

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Silently fail — cleanup is best-effort, must not break the app
        error_log('[auto_cleanup] Error: ' . $e->getMessage());
    }
}
