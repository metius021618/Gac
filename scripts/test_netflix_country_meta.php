<?php
require __DIR__ . '/../vendor/autoload.php';
use Gac\Helpers\NetflixEmailMeta;

$samples = [
    'Netflix México' => '¿Preguntas? Comunícate al 800 953 9947 Netflix México S. de R.L. de C.V.',
    'USA Albright' => '¿Preguntas? Comunícate al 1-866-952-4456 121 Albright Way, Los Gatos, CA 95032, EE. UU.',
    'España' => 'Netflix Servicios de Transmisión España, S.L.U. Netflix España',
    'Brasil' => 'Netflix Entretenimento Brasil, Ltda.',
    'pixel-ratio CSS' => '@media screen and (-webkit-min-device-pixel-ratio: 0) and (max-width: 499px)',
    'Perú' => 'Comunícate al 0 800 00 164 Netflix Perú S.A.C.',
];

foreach ($samples as $label => $html) {
    $m = NetflixEmailMeta::extract($html);
    echo $label, ' => ', json_encode($m, JSON_UNESCAPED_UNICODE), PHP_EOL;
}
