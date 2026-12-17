<?php
/**
 * features/civicfix/queries.php
 * -----------------------------
 * Raw SQL for CivicFix issue reporting: ISSUE_REPORT with its ISSUE_IMAGE
 * photos, ISSUE_CATEGORY, CAMPUS_AREA and the reporter in USERS.
 *
 * Status values: issue_report.status has no CHECK constraint in
 * db/schema.sql, only DEFAULT 'Open'. The app uses the fixed list in
 * STATUSES; a new report always takes the column default ('Open').
 *
 * Every value goes in as a ? parameter. listIssues() adds optional WHERE
 * lines, but each line is fixed SQL text; only ? values change.
 */

declare(strict_types=1);

final class CivicFixQueries
{
    public const STATUSES = ['Open', 'In Progress', 'Resolved'];

    /**
     * The issue feed, newest first, with category name, area name, the
     * reporter's name, the first photo's id (MIN(image_id), or NULL) and the
     * photo count, each from a scalar sub-query on issue_image.
     *
     * $filters (already validated, null = not filtering):
     *   status, category_id, area_id, user_id (for "My reports").
     */
    public static function listIssues(PDO $db, array $filters): array
    {
        $sql = "
            SELECT ir.issue_id, ir.title, ir.status, ir.created_at, ir.user_id,
                   ic.category_name, ca.area_name, u.full_name AS reporter_name,
                   (SELECT MIN(ii.image_id) FROM issue_image ii WHERE ii.issue_id = ir.issue_id) AS first_image_id,
                   (SELECT COUNT(*)         FROM issue_image ii WHERE ii.issue_id = ir.issue_id) AS image_count
            FROM issue_report ir
            JOIN issue_category ic ON ic.category_id = ir.category_id
            JOIN campus_area ca    ON ca.area_id     = ir.area_id
            JOIN users u           ON u.user_id      = ir.user_id
            WHERE TRUE
        ";
        $params = [];
        if ($filters['status'] !== null) {
            $sql .= " AND ir.status = ?";
            $params[] = $filters['status'];
        }
        if ($filters['category_id'] !== null) {
            $sql .= " AND ir.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if ($filters['area_id'] !== null) {
            $sql .= " AND ir.area_id = ?";
            $params[] = $filters['area_id'];
        }
        if ($filters['user_id'] !== null) {
            $sql .= " AND ir.user_id = ?";
            $params[] = $filters['user_id'];
        }
        $sql .= " ORDER BY ir.created_at DESC, ir.issue_id DESC";
        return run($db, $sql, $params)->fetchAll();
    }

    /** One issue with its category, area and reporter, or null. */
    public static function findIssue(PDO $db, int $issueId): ?array
    {
        $sql = "
            SELECT ir.issue_id, ir.title, ir.description, ir.status, ir.created_at, ir.user_id,
                   ic.category_name, ca.area_name, u.full_name AS reporter_name
            FROM issue_report ir
            JOIN issue_category ic ON ic.category_id = ir.category_id
            JOIN campus_area ca    ON ca.area_id     = ir.area_id
            JOIN users u           ON u.user_id      = ir.user_id
            WHERE ir.issue_id = ?
        ";
        $row = run($db, $sql, [$issueId])->fetch();
        return $row === false ? null : $row;
    }

    /** The photo ids of one issue, in upload order. */
    public static function listImageIds(PDO $db, int $issueId): array
    {
        $sql = "SELECT image_id FROM issue_image WHERE issue_id = ? ORDER BY image_id";
        return array_map('intval', run($db, $sql, [$issueId])->fetchAll(PDO::FETCH_COLUMN));
    }

    /** One photo row (its stored filename), or null. */
    public static function findImage(PDO $db, int $imageId): ?array
    {
        $sql = "SELECT image_id, issue_id, image_path FROM issue_image WHERE image_id = ?";
        $row = run($db, $sql, [$imageId])->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Insert a new report and return its issue_id. status and created_at
     * are left to the column defaults ('Open', CURRENT_TIMESTAMP).
     */
    public static function createIssue(PDO $db, int $userId, int $areaId, int $categoryId,
                                       string $title, string $description): int
    {
        $sql = "
            INSERT INTO issue_report (user_id, area_id, category_id, title, description)
            VALUES (?, ?, ?, ?, ?)
        ";
        run($db, $sql, [$userId, $areaId, $categoryId, $title, $description]);
        return (int) $db->lastInsertId();
    }

    /**
     * Insert a report with an explicit status and time. Used only by the
     * demo seed script (db/seed_civicfix_demo.php) to show a mix of states.
     */
    public static function createIssueWithStatus(PDO $db, int $userId, int $areaId, int $categoryId,
                                                 string $title, string $description,
                                                 string $status, string $createdAt): int
    {
        $sql = "
            INSERT INTO issue_report (user_id, area_id, category_id, title, description, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ";
        run($db, $sql, [$userId, $areaId, $categoryId, $title, $description, $status, $createdAt]);
        return (int) $db->lastInsertId();
    }

    /**
     * Delete one issue and return the filenames of its photos, so the caller
     * can remove them from disk after the transaction commits. Returns null
     * when the issue does not exist.
     *
     * issue_image, assignment, status_history, resolution and issue_feedback
     * all reference issue_report with ON DELETE CASCADE, so one DELETE
     * removes the issue together with every row that belongs to it.
     */
    public static function deleteIssue(PDO $db, int $issueId): ?array
    {
        // Lock the issue row so no photo can be added while we delete it.
        $found = run($db, "SELECT issue_id FROM issue_report WHERE issue_id = ? FOR UPDATE", [$issueId])->fetch();
        if ($found === false) {
            return null;
        }
        $files = run($db, "SELECT image_path FROM issue_image WHERE issue_id = ?", [$issueId])->fetchAll(PDO::FETCH_COLUMN);
        run($db, "DELETE FROM issue_report WHERE issue_id = ?", [$issueId]);
        return $files;
    }

    /** Record one stored photo file (its random filename only) for an issue. */
    public static function addImage(PDO $db, int $issueId, string $filename): void
    {
        run($db, "INSERT INTO issue_image (issue_id, image_path) VALUES (?, ?)", [$issueId, $filename]);
    }

    // -----------------------------------------------------------------------
    // Lookups (form dropdowns, validation, the seed script)
    // -----------------------------------------------------------------------

    /** Every issue category, alphabetical. */
    public static function listCategories(PDO $db): array
    {
        return run($db, "SELECT category_id, category_name FROM issue_category ORDER BY category_name")->fetchAll();
    }

    /** Every campus area in walking order (the area_id order of schema.sql). */
    public static function listAreas(PDO $db): array
    {
        return run($db, "SELECT area_id, area_name FROM campus_area ORDER BY area_id")->fetchAll();
    }

    /** True if this issue category exists. */
    public static function categoryExists(PDO $db, int $categoryId): bool
    {
        return run($db, "SELECT 1 FROM issue_category WHERE category_id = ?", [$categoryId])->fetch() !== false;
    }

    /** True if this campus area exists. */
    public static function areaExists(PDO $db, int $areaId): bool
    {
        return run($db, "SELECT 1 FROM campus_area WHERE area_id = ?", [$areaId])->fetch() !== false;
    }

    /** id lookups by name or email, for the seed script (null if missing). */
    public static function findUserIdByEmail(PDO $db, string $email): ?int
    {
        $id = run($db, "SELECT user_id FROM users WHERE email = ?", [$email])->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public static function findCategoryIdByName(PDO $db, string $name): ?int
    {
        $id = run($db, "SELECT category_id FROM issue_category WHERE category_name = ?", [$name])->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public static function findAreaIdByName(PDO $db, string $name): ?int
    {
        $id = run($db, "SELECT area_id FROM campus_area WHERE area_name = ?", [$name])->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** True if a report with exactly this title exists (keeps the seed idempotent). */
    public static function issueTitleExists(PDO $db, string $title): bool
    {
        return run($db, "SELECT 1 FROM issue_report WHERE title = ?", [$title])->fetch() !== false;
    }
}
