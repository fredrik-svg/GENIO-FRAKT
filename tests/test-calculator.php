<?php
/**
 * Fristående tester för fraktberäkningen. Kör: php tests/test-calculator.php
 */
define('GENIO_FRAKT_TESTING', true);
require __DIR__ . '/../fraktberakning-woo/includes/class-calculator.php';

$classes = [
    'fk1' => ['first' => 79,  'additional' => 19, 'separate' => false, 'enabled' => true],
    'fk2' => ['first' => 129, 'additional' => 29, 'separate' => false, 'enabled' => true],
    'fk3' => ['first' => 179, 'additional' => 39, 'separate' => false, 'enabled' => true],
    'fk4' => ['first' => 249, 'additional' => 0,  'separate' => false, 'enabled' => true],
];

$fail = 0;
function check($name, $expected, $actual) {
    global $fail;
    $ok = abs($expected - $actual) < 0.001;
    if (!$ok) { $fail++; }
    printf("%s  %-48s förväntat %7.2f  fick %7.2f\n", $ok ? 'OK  ' : 'FEL ', $name, $expected, $actual);
}
$calc = function ($lines, $cls = null, $max = 249) use ($classes) {
    return Genio_Frakt_Calculator::calculate($lines, $cls ?: $classes, $max)['cost'];
};

check('1×FK1',                               79,  $calc(['fk1' => 1]));
check('3×FK1',                               117, $calc(['fk1' => 3]));
check('1×FK2 + 1×FK1',                       148, $calc(['fk2' => 1, 'fk1' => 1]));
check('1×FK3 + 2×FK1',                       217, $calc(['fk1' => 2, 'fk3' => 1]));
check('2×FK3 + 1×FK2 (under tak)',           247, $calc(['fk3' => 2, 'fk2' => 1]));
check('3×FK3 + 1×FK2 (tak 249)',             249, $calc(['fk3' => 3, 'fk2' => 1]));
check('2×FK3 + 1×FK2 (utan tak)',            247, $calc(['fk3' => 2, 'fk2' => 1], null, 0));
check('FK4 + 5×FK1 (tak)',                   249, $calc(['fk4' => 1, 'fk1' => 5]));
check('FK4 + 2×FK1 utan tak',                287, $calc(['fk4' => 1, 'fk1' => 2], null, 0));
check('Tom vagn',                            0,   $calc([]));
check('Okänd klass ignoreras',               79,  $calc(['fk1' => 1, 'okand' => 3]));
check('Antal 0 ignoreras',                   79,  $calc(['fk1' => 1, 'fk2' => 0]));

$sep = $classes;
$sep['fk4']['separate'] = true;
check('FK4 separat + 1×FK1 (utan tak)',      328, $calc(['fk4' => 1, 'fk1' => 1], $sep, 0));
check('FK4 separat + 1×FK2 + 1×FK1 (utan tak)', 397, $calc(['fk4' => 1, 'fk2' => 1, 'fk1' => 1], $sep, 0));
check('FK4 separat + 1×FK1 (tak 249)',       249, $calc(['fk4' => 1, 'fk1' => 1], $sep, 249));

$dis = $classes;
$dis['fk3']['enabled'] = false;
check('Avaktiverad klass ignoreras',         79,  $calc(['fk3' => 1, 'fk1' => 1], $dis));

$r = Genio_Frakt_Calculator::calculate(['fk1' => 2, 'fk3' => 1], $classes, 249);
check('Dominerande klass = fk3', 1, $r['lead'] === 'fk3' ? 1 : 0);

echo $fail ? "\n$fail test misslyckades\n" : "\nAlla tester gick igenom\n";
exit($fail ? 1 : 0);
