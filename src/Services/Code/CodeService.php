<?php
/**
 * GAC - Servicio de Códigos
 * 
 * Lógica de negocio para gestión de códigos
 * 
 * @package Gac\Services\Code
 */

namespace Gac\Services\Code;

use Gac\Repositories\CodeRepository;
use Gac\Repositories\PlatformRepository;
use Gac\Repositories\UserAccessRepository;
use Gac\Repositories\EmailAccountRepository;
use Gac\Repositories\SettingsRepository;
use Gac\Repositories\EmailSubjectRepository;
use Gac\Helpers\NetflixEmailMeta;

class CodeService
{
    private CodeRepository $codeRepository;
    private PlatformRepository $platformRepository;
    private UserAccessRepository $userAccessRepository;
    private EmailAccountRepository $emailAccountRepository;
    private SettingsRepository $settingsRepository;
    private EmailSubjectRepository $emailSubjectRepository;

    public function __construct()
    {
        $this->codeRepository = new CodeRepository();
        $this->platformRepository = new PlatformRepository();
        $this->userAccessRepository = new UserAccessRepository();
        $this->emailAccountRepository = new EmailAccountRepository();
        $this->settingsRepository = new SettingsRepository();
        $this->emailSubjectRepository = new EmailSubjectRepository();
    }

    /**
     * Consultar código disponible para una plataforma
     * 
     * @param string $platformSlug Slug de la plataforma
     * @param string $userEmail Email del usuario que consulta
     * @param string $username Username del usuario
     * @return array Resultado de la consulta
     */
    public function consultCode(string $platformSlug, string $userEmail, string $username): array
    {
        $userEmail = trim($userEmail);
        $username = trim($username);

        // Validar email
        if (!filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'message' => 'El email ingresado no es válido'
            ];
        }

        // Validar username
        if (strlen(trim($username)) < 3) {
            return [
                'success' => false,
                'message' => 'El usuario debe tener al menos 3 caracteres'
            ];
        }

        // Obtener plataforma
        $platform = $this->platformRepository->findByName($platformSlug);
        
        if (!$platform) {
            return [
                'success' => false,
                'message' => 'Plataforma no encontrada'
            ];
        }

        // Verificar que la plataforma esté habilitada
        if (!$platform['enabled']) {
            return [
                'success' => false,
                'message' => 'Esta plataforma no está disponible actualmente'
            ];
        }

        // Clave maestra: si está habilitada y el campo "Usuario" coincide con la clave configurada, no se exige user_access.
        $masterEnabled = $this->settingsRepository->getValue('master_consult_enabled', '0') === '1';
        $masterUsername = trim($this->settingsRepository->getValue('master_consult_username', ''));
        $isMasterKeyUsed = $masterEnabled && $masterUsername !== ''
            && strcasecmp($username, $masterUsername) === 0;

        // Si no es clave maestra, verificar que el usuario tenga acceso registrado
        if (!$isMasterKeyUsed && !$this->userAccessRepository->verifyAccess($userEmail, $username, $platform['id'])) {
            return [
                'success' => false,
                'message' => 'No tienes acceso registrado para esta plataforma. Contacta al administrador.'
            ];
        }

        // Si el correo es @gmail.com, buscar solo códigos leídos desde Gmail (no mezclar con IMAP)
        // Si el correo es @outlook.com/@hotmail.com/@live.com, buscar solo códigos leídos desde Outlook
        $userEmailLower = strtolower(trim($userEmail));
        $originFilter = null;
        if (substr($userEmailLower, -11) === '@gmail.com') {
            $originFilter = 'gmail';
        } elseif (substr($userEmailLower, -12) === '@outlook.com' || substr($userEmailLower, -11) === '@hotmail.com' || substr($userEmailLower, -9) === '@live.com') {
            $originFilter = 'outlook';
        }

        $logDir = defined('BASE_PATH') ? BASE_PATH . DIRECTORY_SEPARATOR . 'logs' : (__DIR__ . '/../../logs');
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $consultLogFile = $logDir . DIRECTORY_SEPARATOR . 'consult_debug.log';

        // Log: correo que recibimos en la consulta y correo/origen para el que buscamos
        @file_put_contents($consultLogFile, date('Y-m-d H:i:s') . " [CONSULT] correo_recibido=" . $userEmail . " → buscando_codigo_para_recipient=" . $userEmail . " origin_filtro=" . ($originFilter ?? 'cualquiera') . " platform=" . ($platform['display_name'] ?? $platformSlug) . " master_key=" . ($isMasterKeyUsed ? 'si' : 'no') . "\n", FILE_APPEND | LOCK_EX);

        // Buscar el último correo visible (especiales solo si el Usuario tiene permiso en ese asunto)
        if ($isMasterKeyUsed) {
            $lastEmail = $this->codeRepository->findLastEmail($platform['id'], $userEmail, $originFilter);
        } else {
            $lastEmail = $this->codeRepository->findLastVisibleEmail($platform['id'], $userEmail, $username, $originFilter);
        }

        // Nunca devolver un código de otro destinatario (por si hubiera algún fallo en BD o en otra ruta)
        if ($lastEmail && strtolower(trim($lastEmail['recipient_email'] ?? '')) !== $userEmailLower) {
            $lastEmail = null;
        }

        if ($lastEmail) {
            @file_put_contents($consultLogFile, date('Y-m-d H:i:s') . " [CONSULT] ENCONTRADO: code_id=" . ($lastEmail['id'] ?? '') . " origin=" . ($lastEmail['origin'] ?? '') . " recipient_email=" . ($lastEmail['recipient_email'] ?? '') . " received_at=" . ($lastEmail['received_at'] ?? '') . "\n", FILE_APPEND | LOCK_EX);
        } else {
            @file_put_contents($consultLogFile, date('Y-m-d H:i:s') . " [CONSULT] NO_ENCONTRADO: buscamos recipient=" . $userEmail . " origin_filtro=" . ($originFilter ?? 'cualquiera') . "\n", FILE_APPEND | LOCK_EX);
        }

        if (!$lastEmail) {
            return [
                'success' => false,
                'message' => 'No se encontraron correos para esta plataforma. Por favor intenta más tarde.'
            ];
        }

        // Calcular tiempo transcurrido
        $minutesAgo = $lastEmail['minutes_ago'] ?? 0;
        $timeAgoText = $lastEmail['time_ago_text'] ?? 'hace tiempo';

        // Fecha para mostrar en zona horaria Perú (America/Lima, GMT-5)
        $receivedAtDisplay = $this->formatReceivedAtForPeru($lastEmail['received_at'] ?? '');

        // Retornar el correo completo (sin marcar como consumido, solo mostrar)
        $response = [
            'success' => true,
            'message' => $isMasterKeyUsed ? 'Correo encontrado (clave maestra)' : 'Correo encontrado',
            'platform' => $platform['display_name'],
            'platform_slug' => $platform['name'] ?? $platformSlug,
            'received_at' => $lastEmail['received_at'],
            'received_at_display' => $receivedAtDisplay,
            'minutes_ago' => $minutesAgo,
            'time_ago_text' => $timeAgoText,
            'email_from' => $lastEmail['email_from'] ?? '',
            'email_subject' => $lastEmail['subject'] ?? 'Sin asunto',
            'email_body' => $lastEmail['email_body'] ?? ''
        ];
        if ($isMasterKeyUsed) {
            $response['is_master_view'] = true;
            $response['recipient_email'] = $lastEmail['recipient_email'] ?? $userEmail;
        }
        $response = $this->attachNetflixMetaIfNeeded($response, $platformSlug);
        return $response;
    }

    /**
     * Consultar correo Modo Hogar (vista /hogar).
     * Busca el último correo cuyo asunto coincida exactamente con alguno
     * registrado en email_subjects.category = modo_hogar.
     *
     * @param string $userEmail Email del usuario que consulta
     * @return array Resultado de la consulta
     */
    public function consultCodeNetflix(string $userEmail): array
    {
        if (!filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'message' => 'El email ingresado no es válido'
            ];
        }

        $userEmailLower = strtolower(trim($userEmail));
        $originFilter = null;
        if (substr($userEmailLower, -11) === '@gmail.com') {
            $originFilter = 'gmail';
        } elseif (substr($userEmailLower, -12) === '@outlook.com' || substr($userEmailLower, -11) === '@hotmail.com' || substr($userEmailLower, -9) === '@live.com') {
            $originFilter = 'outlook';
        }

        $subjects = $this->emailSubjectRepository->getModoHogarSubjectLines();
        if ($subjects === []) {
            return [
                'success' => false,
                'message' => 'No hay asuntos configurados en MODO HOGAR. Regístralos en Asuntos de correo.'
            ];
        }

        $lastEmail = $this->codeRepository->findLastEmailBySubjects($userEmailLower, $subjects, $originFilter);

        if (!$lastEmail || strtolower(trim($lastEmail['recipient_email'] ?? '')) !== $userEmailLower) {
            return [
                'success' => false,
                'message' => 'No se encontraron correos de Modo Hogar para este correo. Espera 5–15 segundos desde el envío del código antes de consultar.'
            ];
        }

        $minutesAgo = $lastEmail['minutes_ago'] ?? 0;
        $receivedAtDisplay = $this->formatReceivedAtForPeru($lastEmail['received_at'] ?? '');
        $response = [
            'success' => true,
            'message' => 'Correo encontrado',
            'platform' => 'Hogar',
            'platform_slug' => 'netflix',
            'received_at' => $lastEmail['received_at'],
            'received_at_display' => $receivedAtDisplay,
            'minutes_ago' => $minutesAgo,
            'time_ago_text' => $lastEmail['time_ago_text'] ?? 'hace tiempo',
            'email_from' => $lastEmail['email_from'] ?? '',
            'email_subject' => $lastEmail['subject'] ?? '',
            'email_body' => $lastEmail['email_body'] ?? ''
        ];
        return $this->attachNetflixMetaIfNeeded($response, 'netflix');
    }

    /**
     * Consultar correo Modo Viaje (vista /MViaje).
     * Busca el último correo cuyo asunto coincida exactamente con alguno
     * registrado en email_subjects.category = modo_viaje.
     */
    public function consultCodeModoViaje(string $userEmail): array
    {
        if (!filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'message' => 'El email ingresado no es válido'
            ];
        }

        $userEmailLower = strtolower(trim($userEmail));
        $originFilter = null;
        if (substr($userEmailLower, -11) === '@gmail.com') {
            $originFilter = 'gmail';
        } elseif (substr($userEmailLower, -12) === '@outlook.com' || substr($userEmailLower, -11) === '@hotmail.com' || substr($userEmailLower, -9) === '@live.com') {
            $originFilter = 'outlook';
        }

        $subjects = $this->emailSubjectRepository->getModoViajeSubjectLines();
        if ($subjects === []) {
            return [
                'success' => false,
                'message' => 'No hay asuntos configurados en MODO VIAJE. Regístralos en Asuntos de correo.'
            ];
        }

        $lastEmail = $this->codeRepository->findLastEmailBySubjects($userEmailLower, $subjects, $originFilter);

        if (!$lastEmail || strtolower(trim($lastEmail['recipient_email'] ?? '')) !== $userEmailLower) {
            return [
                'success' => false,
                'message' => 'No se encontraron correos de Modo Viaje para este correo. Espera unos segundos desde el envío y vuelve a consultar.'
            ];
        }

        $minutesAgo = $lastEmail['minutes_ago'] ?? 0;
        $receivedAtDisplay = $this->formatReceivedAtForPeru($lastEmail['received_at'] ?? '');
        $response = [
            'success' => true,
            'message' => 'Correo encontrado',
            'platform' => 'Modo Viaje',
            'platform_slug' => 'netflix',
            'received_at' => $lastEmail['received_at'],
            'received_at_display' => $receivedAtDisplay,
            'minutes_ago' => $minutesAgo,
            'time_ago_text' => $lastEmail['time_ago_text'] ?? 'hace tiempo',
            'email_from' => $lastEmail['email_from'] ?? '',
            'email_subject' => $lastEmail['subject'] ?? '',
            'email_body' => $lastEmail['email_body'] ?? ''
        ];
        return $this->attachNetflixMetaIfNeeded($response, 'netflix');
    }

    /**
     * Adjuntar IP/dispositivo/ubicación solo para Netflix (si vienen en el HTML).
     */
    private function attachNetflixMetaIfNeeded(array $response, string $platformSlug): array
    {
        $slug = strtolower(trim($platformSlug));
        if ($slug !== 'netflix' && stripos((string) ($response['platform'] ?? ''), 'netflix') === false) {
            return $response;
        }

        $meta = NetflixEmailMeta::extract($response['email_body'] ?? '');
        $response['netflix_ip'] = $meta['ip'];
        $response['netflix_device'] = null;
        $response['netflix_location'] = $meta['location'];
        $response['netflix_country_code'] = $meta['country_code'];
        $response['netflix_country_name'] = $meta['country_name'];
        $response['netflix_country_flag'] = $meta['country_flag'];
        $response['netflix_ip_location'] = $meta['ip_location'];
        return $response;
    }

    /**
     * Formatear received_at para mostrar. El cron guarda ya en hora Perú (cabecera Date del correo).
     * Si tiene "Z" (datos antiguos en UTC), convertir a Lima; si no, es ya hora Perú.
     */
    private function formatReceivedAtForPeru(string $receivedAt): string
    {
        $receivedAt = trim($receivedAt);
        if ($receivedAt === '') {
            return '';
        }
        try {
            if (str_contains($receivedAt, 'Z')) {
                $parseStr = preg_replace('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})Z$/', '$1T$2Z', $receivedAt);
                $dt = new \DateTime($parseStr);
                $dt->setTimezone(new \DateTimeZone('America/Lima'));
            } else {
                $dt = new \DateTime($receivedAt, new \DateTimeZone('America/Lima'));
            }
            if (class_exists(\IntlDateFormatter::class)) {
                $fmt = new \IntlDateFormatter(
                    'es_PE',
                    \IntlDateFormatter::LONG,
                    \IntlDateFormatter::SHORT,
                    'America/Lima',
                    \IntlDateFormatter::GREGORIAN,
                    'd \'de\' MMMM \'de\' y, h:mm a'
                );
                return $fmt->format($dt);
            }
            return $dt->format('d/m/Y H:i');
        } catch (\Exception $e) {
            return $receivedAt;
        }
    }

    /**
     * Guardar código extraído
     * 
     * @param array $codeData Datos del código extraído
     * @param int $emailAccountId ID de la cuenta de email
     * @return int|null ID del código guardado o null si hay error
     */
    public function saveExtractedCode(array $codeData, int $emailAccountId): ?int
    {
        // Obtener plataforma
        $platform = $this->platformRepository->findByName($codeData['platform']);
        
        if (!$platform) {
            error_log("Plataforma no encontrada: {$codeData['platform']}");
            return null;
        }

        // Verificar si el código ya existe
        if ($this->codeRepository->codeExists($codeData['code'], $platform['id'], $emailAccountId)) {
            error_log("Código duplicado: {$codeData['code']} para plataforma {$codeData['platform']}");
            return null;
        }

        // Preparar datos para guardar
        $data = [
            'email_account_id' => $emailAccountId,
            'platform_id' => $platform['id'],
            'code' => $codeData['code'],
            'email_from' => $codeData['from'] ?? null,
            'subject' => $codeData['subject'] ?? null,
            'received_at' => $codeData['date'] ?? date('Y-m-d H:i:s'),
            'origin' => $codeData['origin'] ?? 'imap'
        ];

        // Guardar código
        $codeId = $this->codeRepository->save($data);

        if ($codeId) {
            // Guardar también en warehouse - Deshabilitado temporalmente
            // $data['id'] = $codeId;
            // $this->codeRepository->saveToWarehouse($data);
        }

        return $codeId;
    }

    /**
     * Obtener estadísticas de códigos
     * 
     * @return array
     */
    public function getStats(): array
    {
        return $this->codeRepository->getStats();
    }

    /**
     * Obtener todas las plataformas habilitadas
     * 
     * @return array
     */
    public function getEnabledPlatforms(): array
    {
        $platforms = $this->platformRepository->findAllEnabled();
        
        $result = [];
        foreach ($platforms as $platform) {
            $result[$platform['name']] = $platform['display_name'];
        }
        
        return $result;
    }
}