<?php
/**
 * Extrae IP / país (IP LOCATION) desde el HTML de correos Netflix.
 * El país se deduce del pie legal (Netflix México, España, Perú, etc.).
 */
namespace Gac\Helpers;

class NetflixEmailMeta
{
    /** @var array<string, array{code:string,name:string,flag:string}> */
    private const COUNTRIES = [
        'mexico' => ['code' => 'MX', 'name' => 'México', 'flag' => '🇲🇽'],
        'méxico' => ['code' => 'MX', 'name' => 'México', 'flag' => '🇲🇽'],
        'peru' => ['code' => 'PE', 'name' => 'Perú', 'flag' => '🇵🇪'],
        'perú' => ['code' => 'PE', 'name' => 'Perú', 'flag' => '🇵🇪'],
        'españa' => ['code' => 'ES', 'name' => 'España', 'flag' => '🇪🇸'],
        'spain' => ['code' => 'ES', 'name' => 'España', 'flag' => '🇪🇸'],
        'brasil' => ['code' => 'BR', 'name' => 'Brasil', 'flag' => '🇧🇷'],
        'brazil' => ['code' => 'BR', 'name' => 'Brasil', 'flag' => '🇧🇷'],
        'chile' => ['code' => 'CL', 'name' => 'Chile', 'flag' => '🇨🇱'],
        'colombia' => ['code' => 'CO', 'name' => 'Colombia', 'flag' => '🇨🇴'],
        'argentina' => ['code' => 'AR', 'name' => 'Argentina', 'flag' => '🇦🇷'],
        'united states' => ['code' => 'US', 'name' => 'Estados Unidos', 'flag' => '🇺🇸'],
        'estados unidos' => ['code' => 'US', 'name' => 'Estados Unidos', 'flag' => '🇺🇸'],
        'usa' => ['code' => 'US', 'name' => 'Estados Unidos', 'flag' => '🇺🇸'],
        'ee. uu' => ['code' => 'US', 'name' => 'Estados Unidos', 'flag' => '🇺🇸'],
        'ee.uu' => ['code' => 'US', 'name' => 'Estados Unidos', 'flag' => '🇺🇸'],
        'netherlands' => ['code' => 'NL', 'name' => 'Países Bajos', 'flag' => '🇳🇱'],
        'países bajos' => ['code' => 'NL', 'name' => 'Países Bajos', 'flag' => '🇳🇱'],
        'paises bajos' => ['code' => 'NL', 'name' => 'Países Bajos', 'flag' => '🇳🇱'],
    ];

    /**
     * @return array{
     *   ip:?string,
     *   device:?string,
     *   location:?string,
     *   country_code:?string,
     *   country_name:?string,
     *   country_flag:?string,
     *   ip_location:?string
     * }
     */
    public static function extract(?string $html): array
    {
        $empty = [
            'ip' => null,
            'device' => null,
            'location' => null,
            'country_code' => null,
            'country_name' => null,
            'country_flag' => null,
            'ip_location' => null,
        ];

        $html = (string) ($html ?? '');
        if ($html === '') {
            return $empty;
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        $country = self::extractCountry($text);
        $ip = self::extractIp($text);
        $location = self::extractLocation($text);

        $ipLocation = null;
        if ($country !== null) {
            $ipLocation = trim(($country['flag'] ?? '') . ' ' . ($country['code'] ?? '') . ' · ' . ($country['name'] ?? ''));
        } elseif ($location !== null) {
            $ipLocation = $location;
        }

        return [
            'ip' => $ip,
            'device' => null, // ya no se muestra; se usa IP LOCATION
            'location' => $location,
            'country_code' => $country['code'] ?? null,
            'country_name' => $country['name'] ?? null,
            'country_flag' => $country['flag'] ?? null,
            'ip_location' => $ipLocation,
        ];
    }

    /**
     * @return array{code:string,name:string,flag:string}|null
     */
    private static function extractCountry(string $text): ?array
    {
        // 1) "Netflix México", "Netflix España S.L.", "Netflix Entretenimento Brasil"
        if (preg_match(
            '/Netflix(?:\s+(?:Servicios[^,]{0,40}|Entretenimento|Entertainment|Streaming|International))?\s+'
            . '(México|Mexico|Perú|Peru|España|Spain|Brasil|Brazil|Chile|Colombia|Argentina)\b/iu',
            $text,
            $m
        )) {
            $hit = self::mapCountry(mb_strtolower($m[1], 'UTF-8'));
            if ($hit !== null) {
                return $hit;
            }
        }

        // 2) Pie USA: Albright Way / Los Gatos
        if (preg_match('/Albright\s*Way|Los\s*Gatos,\s*CA|1-866-952-4456/iu', $text)) {
            return self::COUNTRIES['united states'];
        }

        // 3) Netflix International B.V. (Holanda)
        if (preg_match('/Netflix\s+International\s+B\.?\s*V/iu', $text)) {
            return self::COUNTRIES['netherlands'];
        }

        // 4) Ubicación aproximada con nombre de país
        if (preg_match(
            '/(?:Ubicaci[oó]n\s*aproximada|Approximate\s*location|Location)\s*[:\-]\s*([^.]{3,80})/iu',
            $text,
            $m
        )) {
            $chunk = mb_strtolower($m[1], 'UTF-8');
            foreach (self::COUNTRIES as $needle => $info) {
                if (mb_strpos($chunk, $needle) !== false) {
                    return $info;
                }
            }
        }

        // 5) Cualquier mención clara "Netflix <país>" al final del correo
        if (preg_match_all('/Netflix\s+([A-Za-zÁÉÍÓÚáéíóúñÑ]{3,20})/u', $text, $all)) {
            foreach (array_reverse($all[1]) as $word) {
                $hit = self::mapCountry(mb_strtolower($word, 'UTF-8'));
                if ($hit !== null) {
                    return $hit;
                }
            }
        }

        return null;
    }

    /**
     * @return array{code:string,name:string,flag:string}|null
     */
    private static function mapCountry(string $key): ?array
    {
        $key = trim($key);
        return self::COUNTRIES[$key] ?? null;
    }

    private static function extractIp(string $text): ?string
    {
        if (preg_match(
            '/(?:Direcci[oó]n\s*IP|IP\s*Address)\s*[:#\-]?\s*((?:\d{1,3}\.){3}\d{1,3})/iu',
            $text,
            $m
        )) {
            return self::validPublicIp($m[1]) ? $m[1] : null;
        }

        return null;
    }

    private static function extractLocation(string $text): ?string
    {
        if (preg_match(
            '/(?:Ubicaci[oó]n\s*aproximada|Approximate\s*location)\s*[:\-]\s*([^.]{3,80})/iu',
            $text,
            $m
        )) {
            return self::cleanMeta($m[1]);
        }

        return null;
    }

    private static function validPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (preg_match('/^(0\.|127\.|255\.)/', $ip)) {
            return false;
        }
        return true;
    }

    private static function cleanMeta(string $value): ?string
    {
        $value = trim($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = preg_split('/\s+(?:Si |If |Aprobar|Approve|Rechazar|Reject|Nota:|Note:)/u', $value)[0] ?? $value;
        $value = trim($value, " \t\n\r\0\x0B-:;");
        if ($value === '' || mb_strlen($value) < 2) {
            return null;
        }
        return mb_substr($value, 0, 80);
    }
}
