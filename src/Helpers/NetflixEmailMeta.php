<?php
/**
 * Extrae IP / dispositivo / ubicación desde el HTML de correos Netflix.
 */
namespace Gac\Helpers;

class NetflixEmailMeta
{
    /**
     * @return array{ip:?string,device:?string,location:?string}
     */
    public static function extract(?string $html): array
    {
        $html = (string) ($html ?? '');
        if ($html === '') {
            return ['ip' => null, 'device' => null, 'location' => null];
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return [
            'ip' => self::extractIp($text),
            'device' => self::extractDevice($text),
            'location' => self::extractLocation($text),
        ];
    }

    private static function extractIp(string $text): ?string
    {
        if (preg_match(
            '/(?:Direcci[oó]n\s*IP|IP\s*Address|\bIP\b)\s*[:#\-]?\s*((?:\d{1,3}\.){3}\d{1,3})/iu',
            $text,
            $m
        )) {
            return self::validPublicIp($m[1]) ? $m[1] : null;
        }

        if (preg_match_all('/\b((?:\d{1,3}\.){3}\d{1,3})\b/', $text, $all)) {
            foreach ($all[1] as $candidate) {
                if (self::validPublicIp($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private static function extractDevice(string $text): ?string
    {
        if (preg_match(
            '/\b(?:Device|Dispositivo)\s*[:\-]\s*([A-Za-z0-9][A-Za-z0-9 +.\-\/()]{2,60})/iu',
            $text,
            $m
        )) {
            return self::cleanMeta($m[1]);
        }

        // Plantilla Netflix: "...siguiente dispositivo... [marca/modelo]"
        if (preg_match('/siguiente dispositivo(.{0,220})/iu', $text, $m)) {
            $chunk = $m[1];
            if (preg_match(
                '/\b((?:Samsung|LG|Sony|Apple|iPhone|iPad|Android|Windows|Mac|Chrome|Firefox|Edge|Smart\s*TV|Fire\s*TV|Roku|Xbox|PlayStation)[A-Za-z0-9 +.\-\/()]{0,40})/iu',
                $chunk,
                $d
            )) {
                return self::cleanMeta($d[1]);
            }
        }

        return null;
    }

    private static function extractLocation(string $text): ?string
    {
        if (preg_match(
            '/(?:Ubicaci[oó]n\s*aproximada|Approximate\s*location|Location)\s*[:\-]\s*([^.]{3,80})/iu',
            $text,
            $m
        )) {
            return self::cleanMeta($m[1]);
        }

        return null;
    }

    private static function validPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        // Evitar falsos positivos de CSS/versiones (0.x, 127.x, 255.x)
        if (preg_match('/^(0\.|127\.|255\.)/', $ip)) {
            return false;
        }
        return true;
    }

    private static function cleanMeta(string $value): ?string
    {
        $value = trim($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        // Cortar si arrastra la siguiente frase
        $value = preg_split('/\s+(?:Si |If |Aprobar|Approve|Rechazar|Reject|Nota:|Note:)/u', $value)[0] ?? $value;
        $value = trim($value, " \t\n\r\0\x0B-:;");
        if ($value === '' || mb_strlen($value) < 2) {
            return null;
        }
        return mb_substr($value, 0, 80);
    }
}
