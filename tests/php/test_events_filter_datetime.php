<?php
// web/skins/classic/views/events.php should use the DateTime overlap term
// (matching montagereview.php) for its default >= and <= bounds instead of
// StartDateTime, while preserving the existing cookies and avoiding duplicate
// terms when a StartDateTime filter is already supplied.
//
// Run as: php tests/php/test_events_filter_datetime.php

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$src = file_get_contents($root.'/web/skins/classic/views/events.php');
if ($src === false) {
  fwrite(STDERR, "Could not read events.php\n");
  exit(1);
}

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

check('events.php adds DateTime >= default term with zmFilter_StartDateTime cookie',
  (bool)preg_match("/addTerm\(array\('attr' => 'DateTime', 'op' => '>=',\s*'val' => \\\$storedStartTime, 'cnj' => 'and', 'cookie'=>'zmFilter_StartDateTime'\)\)/", $src),
  true);

check('events.php adds DateTime <= default term with zmFilter_EndDateTime cookie',
  (bool)preg_match("/addTerm\(array\('attr' => 'DateTime', 'op' => '<=',\s*'val' => \\\$storedEndTime, 'cnj' => 'and', 'cookie'=>'zmFilter_EndDateTime'\)\)/", $src),
  true);

check('events.php guards default >= term against existing DateTime and StartDateTime terms',
  str_contains($src, "if (!\$filter->has_term('DateTime', '>=') and !\$filter->has_term('StartDateTime', '>='))"),
  true);

check('events.php guards default <= term against existing DateTime and StartDateTime terms',
  str_contains($src, "if (!\$filter->has_term('DateTime', '<=') and !\$filter->has_term('StartDateTime', '<='))"),
  true);

check('events.php sort_terms orders DateTime before StartDateTime and EndDateTime',
  str_contains($src, "\$filter->sort_terms(['Group','Monitor','DateTime','StartDateTime','EndDateTime','Notes','Tags','Archived']);"),
  true);

check('events.php no longer adds default StartDateTime bounds',
  (bool)preg_match("/addTerm\(array\('attr' => 'StartDateTime'/", $src),
  false);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
