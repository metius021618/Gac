<?php
/**
 * GAC - Repositorio de Asuntos de Email
 * 
 * Maneja el acceso a datos de asuntos de email por plataforma
 * 
 * @package Gac\Repositories
 */

namespace Gac\Repositories;

use Gac\Helpers\Database;
use PDO;
use PDOException;

class EmailSubjectRepository
{
    /** Último error: 'duplicate' | 'cross_section' */
    private static string $lastError = '';

    /** Mensaje legible del último conflicto de asunto */
    private static string $lastConflictMessage = '';

    public static function getLastError(): string
    {
        return self::$lastError;
    }

    public static function getLastConflictMessage(): string
    {
        return self::$lastConflictMessage;
    }

    /**
     * Buscar y paginar asuntos de email con filtros
     * 
     * @param string $search Término de búsqueda (asunto o plataforma)
     * @param int $page Página actual
     * @param int $perPage Registros por página
     * @return array ['data' => [], 'total' => int, 'page' => int, 'per_page' => int, 'total_pages' => int]
     */
    public function searchAndPaginate(string $search = '', int $page = 1, int $perPage = 15, string $category = 'general'): array
    {
        try {
            $db = Database::getConnection();
            $params = [];
            $category = $this->normalizeCategory($category);
            $whereClause = 'WHERE es.active = 1 AND es.category = :category';
            $params[':category'] = $category;

            $searchTrim = trim($search);
            if ($searchTrim !== '') {
                $term = mb_strtolower($searchTrim);
                $whereClause .= " AND (
                    LOWER(es.subject_line) LIKE CONCAT('%', :q1, '%')
                    OR LOWER(COALESCE(p.display_name,'')) LIKE CONCAT('%', :q2, '%')
                    OR LOWER(COALESCE(p.name,'')) LIKE CONCAT('%', :q3, '%')
                )";
                $params[':q1'] = $term;
                $params[':q2'] = $term;
                $params[':q3'] = $term;
            }

            // Contar total
            $countSql = "
                SELECT COUNT(*) as total
                FROM email_subjects es
                JOIN platforms p ON es.platform_id = p.id
                {$whereClause}
            ";
            $countStmt = $db->prepare($countSql);
            $countStmt->execute($params);
            $total = (int) $countStmt->fetch(PDO::FETCH_ASSOC)['total'];

            $logFile = defined('BASE_PATH') ? BASE_PATH . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'email_subjects_search.log' : '';
            if ($logFile) {
                @file_put_contents($logFile, date('Y-m-d H:i:s') . ' [repository] search="' . $searchTrim . '" category=' . $category . ' total=' . $total . "\n", FILE_APPEND | LOCK_EX);
            }

            // Calcular paginación
            $totalPages = $perPage > 0 ? ceil($total / $perPage) : 1;
            $offset = ($page - 1) * $perPage;
            $limitClause = $perPage > 0 ? "LIMIT {$perPage} OFFSET {$offset}" : '';
            
            // Obtener datos paginados
            $sql = "
                SELECT 
                    es.id,
                    es.platform_id,
                    es.subject_line,
                    es.category,
                    es.body_match,
                    es.special_action,
                    es.active,
                    es.created_at,
                    es.updated_at,
                    p.name as platform_name,
                    p.display_name as platform_display_name
                FROM email_subjects es
                JOIN platforms p ON es.platform_id = p.id
                {$whereClause}
                ORDER BY es.id DESC
                {$limitClause}
            ";
            
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            return [
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => $totalPages
            ];
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            error_log("Error al buscar y paginar asuntos de email: " . $msg);
            $logFile = defined('BASE_PATH') ? BASE_PATH . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'email_subjects_search.log' : '';
            if ($logFile) {
                @file_put_contents($logFile, date('Y-m-d H:i:s') . ' [repository ERROR] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
            }
            return [
                'data' => [],
                'total' => 0,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => 1
            ];
        }
    }

    /**
     * Normalizar categoría: general | modo_hogar | modo_viaje | especial_leer | especial_no_leer.
     */
    public function normalizeCategory(?string $category): string
    {
        $c = strtolower(trim((string) $category));
        $allowed = ['general', 'modo_hogar', 'modo_viaje', 'especial_leer', 'especial_no_leer'];
        return in_array($c, $allowed, true) ? $c : 'general';
    }

    public function isSpecialCategory(string $category): bool
    {
        $c = $this->normalizeCategory($category);
        return $c === 'especial_leer' || $c === 'especial_no_leer';
    }

    /**
     * Sección de UI: general | modo_hogar | modo_viaje | especiales
     * (especial_leer y especial_no_leer comparten la misma sección).
     */
    public function sectionKey(string $category): string
    {
        $c = $this->normalizeCategory($category);
        if ($this->isSpecialCategory($c)) {
            return 'especiales';
        }
        return $c;
    }

    public function sectionLabel(string $category): string
    {
        return match ($this->sectionKey($category)) {
            'modo_hogar' => 'Código Temporal',
            'modo_viaje' => 'Actualizar Hogar',
            'especiales' => 'Asuntos especiales',
            default => 'Generales',
        };
    }

    /**
     * Normalizar texto de asunto para comparar (trim, espacios, minúsculas).
     */
    public function normalizeSubjectLine(string $subjectLine): string
    {
        $s = trim($subjectLine);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return mb_strtolower($s);
    }

    /**
     * ¿Hay conflicto al guardar/editar este asunto?
     * - No se puede repetir el mismo asunto entre secciones distintas (misma plataforma),
     *   salvo Generales ↔ Asuntos especiales cuando el especial tiene body_match
     *   (mismo asunto, login normal vs cambio de correo / acción sensible).
     * - En la misma sección no especial: no duplicar.
     * - En especiales: mismo asunto OK si el body_match es distinto; mismo body → conflicto.
     *
     * @return array{type:string,existing_category:string,message:string}|null
     */
    public function findSaveConflict(int $platformId, string $subjectLine, string $category, ?string $bodyMatch = null, ?int $excludeId = null): ?array
    {
        $category = $this->normalizeCategory($category);
        $needle = $this->normalizeSubjectLine($subjectLine);
        if ($platformId <= 0 || $needle === '') {
            return null;
        }

        try {
            $db = Database::getConnection();
            $sql = "
                SELECT id, category, subject_line, body_match
                FROM email_subjects
                WHERE active = 1
                  AND platform_id = :platform_id
            ";
            $params = [':platform_id' => $platformId];
            if ($excludeId !== null && $excludeId > 0) {
                $sql .= ' AND id <> :exclude_id';
                $params[':exclude_id'] = $excludeId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            error_log('findSaveConflict: ' . $e->getMessage());
            return null;
        }

        $targetSection = $this->sectionKey($category);
        $needleBody = $this->isSpecialCategory($category)
            ? $this->normalizeSubjectLine((string) ($bodyMatch ?? ''))
            : '';

        foreach ($rows as $row) {
            if ($this->normalizeSubjectLine((string) ($row['subject_line'] ?? '')) !== $needle) {
                continue;
            }
            $existingCat = $this->normalizeCategory((string) ($row['category'] ?? 'general'));
            $existingSection = $this->sectionKey($existingCat);
            $existingBody = $this->normalizeSubjectLine((string) ($row['body_match'] ?? ''));

            if ($existingSection !== $targetSection) {
                // Disney+/Netflix: mismo asunto en Generales (login) y Especiales (cuerpo sensible).
                $pair = [$existingSection, $targetSection];
                $generalEspecial = in_array('general', $pair, true) && in_array('especiales', $pair, true);
                $especialBody = $targetSection === 'especiales' ? $needleBody : $existingBody;
                if ($generalEspecial && $especialBody !== '') {
                    continue;
                }
                $label = $this->sectionLabel($existingCat);
                return [
                    'type' => 'cross_section',
                    'existing_category' => $existingCat,
                    'message' => "Este asunto ya está en «{$label}». No puede repetirse en otra sección.",
                ];
            }

            if ($targetSection !== 'especiales') {
                $label = $this->sectionLabel($existingCat);
                return [
                    'type' => 'duplicate',
                    'existing_category' => $existingCat,
                    'message' => "Ya existe este asunto en «{$label}».",
                ];
            }

            if ($needleBody !== '' && $existingBody !== '' && $needleBody === $existingBody) {
                return [
                    'type' => 'duplicate',
                    'existing_category' => $existingCat,
                    'message' => 'Ya existe un asunto especial con el mismo texto de asunto y cuerpo.',
                ];
            }
        }

        return null;
    }

    /**
     * Asuntos activos de una categoría (texto exacto para consulta /hogar o /MViaje).
     * @return string[]
     */
    public function getSubjectLinesByCategory(string $category): array
    {
        $category = $this->normalizeCategory($category);
        if ($category === 'general') {
            return [];
        }
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare("
                SELECT es.subject_line
                FROM email_subjects es
                INNER JOIN platforms p ON es.platform_id = p.id
                WHERE es.active = 1
                  AND es.category = :category
                  AND p.enabled = 1
                ORDER BY es.id DESC
            ");
            $stmt->execute([':category' => $category]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $lines = [];
            foreach ($rows as $row) {
                $line = trim((string) ($row['subject_line'] ?? ''));
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
            return array_values(array_unique($lines));
        } catch (PDOException $e) {
            error_log('Error getSubjectLinesByCategory: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Asuntos activos de Modo Hogar (consulta /hogar).
     * @return string[]
     */
    public function getModoHogarSubjectLines(): array
    {
        return $this->getSubjectLinesByCategory('modo_hogar');
    }

    /**
     * Asuntos activos de Modo Viaje (consulta /MViaje).
     * @return string[]
     */
    public function getModoViajeSubjectLines(): array
    {
        return $this->getSubjectLinesByCategory('modo_viaje');
    }

    /**
     * Obtener todos los asuntos activos por plataforma (solo plataformas habilitadas).
     * Devuelve ['netflix' => ['asunto1', 'asunto2'], 'disney' => [...], ...]
     * Usado por EmailFilterService para coincidencia EXACTA de asuntos.
     */
    public static function getAllSubjectsByPlatform(): array
    {
        try {
            $db = Database::getConnection();
            $stmt = $db->query("
                SELECT p.name AS platform_name, es.subject_line
                FROM email_subjects es
                INNER JOIN platforms p ON es.platform_id = p.id
                WHERE es.active = 1 AND p.enabled = 1
                  AND es.category IN ('general', 'modo_hogar', 'modo_viaje')
                ORDER BY p.name, es.subject_line
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $result = [];
            foreach ($rows as $row) {
                $name = strtolower(trim($row['platform_name'] ?? ''));
                $line = trim($row['subject_line'] ?? '');
                if ($name === '' || $line === '') {
                    continue;
                }
                if (!isset($result[$name])) {
                    $result[$name] = [];
                }
                $result[$name][] = $line;
            }
            return $result;
        } catch (PDOException $e) {
            error_log("Error getAllSubjectsByPlatform: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener asunto por ID
     * 
     * @param int $id
     * @return array|null
     */
    public function findById(int $id): ?array
    {
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare("
                SELECT 
                    es.id,
                    es.platform_id,
                    es.subject_line,
                    es.category,
                    es.body_match,
                    es.special_action,
                    es.active,
                    es.created_at,
                    es.updated_at,
                    p.name as platform_name,
                    p.display_name as platform_display_name
                FROM email_subjects es
                JOIN platforms p ON es.platform_id = p.id
                WHERE es.id = :id AND es.active = 1
            ");
            
            $stmt->execute([':id' => $id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            return $result ?: null;
        } catch (PDOException $e) {
            error_log("Error al obtener asunto por ID: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Guardar nuevo asunto
     * 
     * @param array $data ['platform_id' => int, 'subject_line' => string, 'category' => string]
     * @return int|false ID del asunto creado o false en caso de error
     */
    public function save(array $data): int|false
    {
        self::$lastError = '';
        self::$lastConflictMessage = '';
        try {
            $db = Database::getConnection();
            $category = $this->normalizeCategory($data['category'] ?? 'general');
            $bodyMatch = $this->isSpecialCategory($category)
                ? trim((string) ($data['body_match'] ?? ''))
                : null;
            $specialAction = null;
            if ($category === 'especial_leer') {
                $specialAction = 'leer';
            } elseif ($category === 'especial_no_leer') {
                $specialAction = 'no_leer';
            }

            $conflict = $this->findSaveConflict(
                (int) $data['platform_id'],
                (string) $data['subject_line'],
                $category,
                $bodyMatch,
                null
            );
            if ($conflict) {
                self::$lastError = $conflict['type'] === 'cross_section' ? 'cross_section' : 'duplicate';
                self::$lastConflictMessage = $conflict['message'];
                return false;
            }

            $stmt = $db->prepare("
                INSERT INTO email_subjects (platform_id, subject_line, category, body_match, special_action, active)
                VALUES (:platform_id, :subject_line, :category, :body_match, :special_action, 1)
            ");
            
            $stmt->execute([
                ':platform_id' => $data['platform_id'],
                ':subject_line' => $data['subject_line'],
                ':category' => $category,
                ':body_match' => $bodyMatch !== '' ? $bodyMatch : null,
                ':special_action' => $specialAction,
            ]);
            
            return (int) $db->lastInsertId();
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            $code = $e->getCode();
            if ($code === '23000' || strpos($msg, '1062') !== false || stripos($msg, 'Duplicate') !== false) {
                self::$lastError = 'duplicate';
                self::$lastConflictMessage = 'Ya existe un asunto con el mismo texto para esta plataforma.';
            }
            error_log("Error al guardar asunto de email: " . $msg);
            return false;
        }
    }

    /**
     * Actualizar asunto
     * 
     * @param int $id
     * @param array $data ['platform_id' => int, 'subject_line' => string, 'category' => string]
     * @return bool
     */
    public function update(int $id, array $data): bool
    {
        self::$lastError = '';
        self::$lastConflictMessage = '';
        try {
            $db = Database::getConnection();
            $category = $this->normalizeCategory($data['category'] ?? 'general');
            $bodyMatch = $this->isSpecialCategory($category)
                ? trim((string) ($data['body_match'] ?? ''))
                : null;
            $specialAction = null;
            if ($category === 'especial_leer') {
                $specialAction = 'leer';
            } elseif ($category === 'especial_no_leer') {
                $specialAction = 'no_leer';
            }

            $conflict = $this->findSaveConflict(
                (int) $data['platform_id'],
                (string) $data['subject_line'],
                $category,
                $bodyMatch,
                $id
            );
            if ($conflict) {
                self::$lastError = $conflict['type'] === 'cross_section' ? 'cross_section' : 'duplicate';
                self::$lastConflictMessage = $conflict['message'];
                return false;
            }

            $stmt = $db->prepare("
                UPDATE email_subjects
                SET platform_id = :platform_id,
                    subject_line = :subject_line,
                    category = :category,
                    body_match = :body_match,
                    special_action = :special_action,
                    updated_at = NOW()
                WHERE id = :id AND active = 1
            ");
            
            return $stmt->execute([
                ':id' => $id,
                ':platform_id' => $data['platform_id'],
                ':subject_line' => $data['subject_line'],
                ':category' => $category,
                ':body_match' => $bodyMatch !== '' ? $bodyMatch : null,
                ':special_action' => $specialAction,
            ]);
        } catch (PDOException $e) {
            error_log("Error al actualizar asunto de email: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Eliminar asunto (soft delete)
     * 
     * @param int $id
     * @return bool
     */
    public function delete(int $id): bool
    {
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare("
                UPDATE email_subjects
                SET active = 0,
                    updated_at = NOW()
                WHERE id = :id
            ");
            
            return $stmt->execute([':id' => $id]);
        } catch (PDOException $e) {
            error_log("Error al eliminar asunto de email: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Contar todos los asuntos activos
     * 
     * @return int
     */
    public function countAll(): int
    {
        try {
            $db = Database::getConnection();
            $stmt = $db->query("SELECT COUNT(*) as count FROM email_subjects WHERE active = 1");
            return (int) ($stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0);
        } catch (PDOException $e) {
            error_log("Error al contar asuntos de email: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Verificar si la tabla existe y tiene datos (para debugging)
     * 
     * @return array
     */
    public function debugTable(): array
    {
        try {
            $db = Database::getConnection();
            
            // Verificar si la tabla existe
            $tableCheck = $db->query("SHOW TABLES LIKE 'email_subjects'")->fetch();
            if (!$tableCheck) {
                return ['error' => 'La tabla email_subjects no existe'];
            }
            
            // Contar registros totales
            $totalCount = $db->query("SELECT COUNT(*) as count FROM email_subjects")->fetch(PDO::FETCH_ASSOC);
            
            // Contar registros activos
            $activeCount = $db->query("SELECT COUNT(*) as count FROM email_subjects WHERE active = 1")->fetch(PDO::FETCH_ASSOC);
            
            // Obtener algunos registros de ejemplo
            $sample = $db->query("
                SELECT es.*, p.name as platform_name, p.display_name 
                FROM email_subjects es 
                LEFT JOIN platforms p ON es.platform_id = p.id 
                LIMIT 5
            ")->fetchAll(PDO::FETCH_ASSOC);
            
            return [
                'table_exists' => true,
                'total_records' => (int) $totalCount['count'],
                'active_records' => (int) $activeCount['count'],
                'sample' => $sample
            ];
        } catch (PDOException $e) {
            error_log("Error en debugTable: " . $e->getMessage());
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Listar usuarios (columna Usuario) con flag de acceso a un asunto especial concreto.
     * @return array<int, array{username:string,can_view:int,accounts:int}>
     */
    public function listViewersForSubject(int $subjectId, string $search = '', int $limit = 200): array
    {
        if ($subjectId <= 0) {
            return [];
        }
        try {
            $db = Database::getConnection();
            $params = [];
            $where = "
                WHERE ua.enabled = 1
                  AND ua.password IS NOT NULL
                  AND TRIM(ua.password) <> ''
                  AND ua.password NOT IN ('Gmail (OAuth)', 'Outlook (OAuth)')
            ";
            $searchTrim = trim($search);
            if ($searchTrim !== '') {
                $where .= ' AND LOWER(ua.password) LIKE CONCAT(\'%\', :q, \'%\')';
                $params[':q'] = mb_strtolower($searchTrim);
            }
            $limit = max(1, min(5000, $limit));
            // Sin JOIN a viewers (evita Illegal mix of collations); se cruza en PHP.
            $sql = "
                SELECT ua.password AS username,
                       COUNT(DISTINCT ua.id) AS accounts
                FROM user_access ua
                {$where}
                GROUP BY ua.password
                ORDER BY ua.password ASC
                LIMIT {$limit}
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $allowed = [];
            $vStmt = $db->prepare("
                SELECT username FROM email_subject_viewers
                WHERE email_subject_id = :sid
            ");
            $vStmt->execute([':sid' => $subjectId]);
            foreach ($vStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $u) {
                $allowed[mb_strtolower(trim((string) $u))] = true;
            }

            $out = [];
            foreach ($rows as $row) {
                $username = (string) ($row['username'] ?? '');
                $can = isset($allowed[mb_strtolower(trim($username))]) ? 1 : 0;
                $out[] = [
                    'username' => $username,
                    'can_view' => $can,
                    'can_view_special' => $can,
                    'accounts' => (int) ($row['accounts'] ?? 0),
                ];
            }
            usort($out, static function ($a, $b) {
                if ($a['can_view'] !== $b['can_view']) {
                    return $b['can_view'] <=> $a['can_view'];
                }
                return strcasecmp($a['username'], $b['username']);
            });
            return $out;
        } catch (PDOException $e) {
            error_log('listViewersForSubject: ' . $e->getMessage());
            return [];
        }
    }

    public function usernameCanViewSubject(int $subjectId, string $username): bool
    {
        $subjectId = (int) $subjectId;
        $username = trim($username);
        if ($subjectId <= 0 || $username === '') {
            return false;
        }
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare("
                SELECT 1 FROM email_subject_viewers
                WHERE email_subject_id = :sid
                  AND LOWER(TRIM(username)) = LOWER(TRIM(:username))
                LIMIT 1
            ");
            $stmt->execute([':sid' => $subjectId, ':username' => $username]);
            return (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('usernameCanViewSubject: ' . $e->getMessage());
            return false;
        }
    }

    public function setSubjectViewer(int $subjectId, string $username, bool $enabled): bool
    {
        $subjectId = (int) $subjectId;
        $username = trim($username);
        if ($subjectId <= 0 || $username === '') {
            return false;
        }
        try {
            $db = Database::getConnection();
            if ($enabled) {
                $stmt = $db->prepare("
                    INSERT IGNORE INTO email_subject_viewers (email_subject_id, username)
                    VALUES (:sid, :username)
                ");
                return $stmt->execute([':sid' => $subjectId, ':username' => $username]);
            }
            $stmt = $db->prepare("
                DELETE FROM email_subject_viewers
                WHERE email_subject_id = :sid AND username = :username
            ");
            return $stmt->execute([':sid' => $subjectId, ':username' => $username]);
        } catch (PDOException $e) {
            error_log('setSubjectViewer: ' . $e->getMessage());
            return false;
        }
    }

    public function setSubjectViewersBulk(int $subjectId, bool $enabled, string $search = ''): bool
    {
        $subjectId = (int) $subjectId;
        if ($subjectId <= 0) {
            return false;
        }
        try {
            $db = Database::getConnection();
            $params = [];
            $where = "
                WHERE enabled = 1
                  AND password IS NOT NULL
                  AND TRIM(password) <> ''
                  AND password NOT IN ('Gmail (OAuth)', 'Outlook (OAuth)')
            ";
            $searchTrim = trim($search);
            if ($searchTrim !== '') {
                $where .= ' AND LOWER(password) LIKE CONCAT(\'%\', :q, \'%\')';
                $params[':q'] = mb_strtolower($searchTrim);
            }
            $stmt = $db->prepare("SELECT DISTINCT password AS username FROM user_access {$where}");
            $stmt->execute($params);
            $usernames = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            if ($enabled) {
                $ins = $db->prepare("
                    INSERT IGNORE INTO email_subject_viewers (email_subject_id, username)
                    VALUES (:sid, :username)
                ");
                foreach ($usernames as $u) {
                    $ins->execute([':sid' => $subjectId, ':username' => (string) $u]);
                }
                return true;
            }

            if ($usernames === []) {
                return true;
            }
            $placeholders = implode(',', array_fill(0, count($usernames), '?'));
            $del = $db->prepare("
                DELETE FROM email_subject_viewers
                WHERE email_subject_id = ?
                  AND username IN ({$placeholders})
            ");
            return $del->execute(array_merge([$subjectId], array_map('strval', $usernames)));
        } catch (PDOException $e) {
            error_log('setSubjectViewersBulk: ' . $e->getMessage());
            return false;
        }
    }
}
