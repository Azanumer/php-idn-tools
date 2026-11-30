<?php
/**
 * IdnTools demo — run from the repo root:
 *
 *   php examples/idn-example.php
 */

declare(strict_types=1);

require __DIR__ . '/../src/IdnTools.php';

use Azanumer\IdnTools\IdnTools;

$domains = [
    'münchen.de',          // German city
    'bücher.example',      // German word with umlaut
    'faß.de',              // sharp s
    'βόλος.com',           // Greek
    'مثال.com',             // Arabic
    '☃.example',           // snowman — encodes with no delimiter
    '💩.la',               // emoji label
    'example.com',         // plain ASCII passes through
    'WWW.MÜNCHEN.DE',      // case is normalised
];

foreach ($domains as $domain) {
    $ascii   = IdnTools::toAscii($domain);
    $unicode = IdnTools::toUnicode($ascii);

    printf(
        "%-18s -> %-24s -> %s  (IDN: %s)\n",
        $domain,
        $ascii,
        $unicode,
        IdnTools::isIdn($domain) ? 'yes' : 'no'
    );
}

echo "\nSingle-label Punycode:\n";
echo '  münchen  -> ' . IdnTools::punycodeEncode('münchen') . "\n";
echo '  mnchen-3ya -> ' . IdnTools::punycodeDecode('mnchen-3ya') . "\n";

echo "\nInvalid input is rejected, not silently mangled:\n";
foreach (['', 'a..b', 'bad_domain!.com', str_repeat('a', 64) . '.com'] as $bad) {
    try {
        IdnTools::toAscii($bad);
        echo "  {$bad} -> (no error?!)\n";
    } catch (InvalidArgumentException $e) {
        echo '  ' . ($bad === '' ? '(empty)' : $bad) . ' -> ' . $e->getMessage() . "\n";
    }
}

try {
    // 'abc' is not valid Punycode output, so the round-trip guard rejects it.
    IdnTools::toUnicode('xn--abc');
    echo "  xn--abc -> (no error?!)\n";
} catch (InvalidArgumentException $e) {
    echo '  xn--abc -> ' . $e->getMessage() . "\n";
}
