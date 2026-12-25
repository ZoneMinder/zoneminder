<?php
// REST API FilterComponent::buildFilter(): LIKE wraps a value without a
// wildcard in %...%, but NOT LIKE did not, so Name NOT LIKE: cam excluded only
// a monitor named exactly cam while Name LIKE: cam found every name containing it.

class App {
  public static function uses($class, $package) {}
}
class Component {}
class BadRequestException extends Exception {}

require_once __DIR__.'/../../web/api/app/Controller/Component/FilterComponent.php';

$failures = 0;
$passes = 0;

function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n";
  }
}

$filter = new FilterComponent();

check('LIKE gets wildcards',
  $filter->buildFilter(array('Name LIKE' => 'cam')),
  array('Name LIKE' => '%cam%')
);
check('NOT LIKE gets the same wildcards',
  $filter->buildFilter(array('Name NOT LIKE' => 'cam')),
  array('Name NOT LIKE' => '%cam%')
);
check('NOT LIKE keeps a pattern that has its own wildcard',
  $filter->buildFilter(array('Name NOT LIKE' => 'cam%')),
  array('Name NOT LIKE' => 'cam%')
);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
