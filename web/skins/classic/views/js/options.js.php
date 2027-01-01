<?php
global $restartWarning;
global $tab;
?>
  const tab = '<?php echo validJsStr($tab) ?>';
const menuItemStrings = {
  menuKey: <?php echo json_encode(translate('Name')) ?>,
  label: <?php echo json_encode(translate('Custom Label')) ?>,
  remove: <?php echo json_encode(translate('Remove')) ?>,
  confirmDelete: <?php echo json_encode(translate('Delete this menu entry?')) ?>,
};
const cloudStrings = {
  testing: <?php echo json_encode(translate('CloudTesting')) ?>,
  failed: <?php echo json_encode(translate('CloudTestFailed')) ?>,
  account: <?php echo json_encode(translate('CloudAccount')) ?>,
  plan: <?php echo json_encode(translate('CloudPlan')) ?>,
  status: <?php echo json_encode(translate('Status')) ?>,
  expires: <?php echo json_encode(translate('CloudExpires')) ?>,
  neverExpires: <?php echo json_encode(translate('CloudNeverExpires')) ?>,
  features: <?php echo json_encode(translate('CloudFeatures')) ?>,
};
var restartWarning = <?php echo empty($restartWarning)?'false':'true' ?>;
if ( restartWarning ) {
  alert( "<?php echo translate('OptionRestartWarning') ?>" );
  history.replaceState(null, '', location.href.replace('&restart=1', ''));
}

