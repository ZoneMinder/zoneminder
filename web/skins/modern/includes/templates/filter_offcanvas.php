<div class="offcanvas offcanvas-end zm-filter-offcanvas" tabindex="-1" id="filterCanvas">
  <div class="offcanvas-header border-bottom">
    <h6 class="offcanvas-title"><?php echo validHtmlStr($titleText); ?></h6>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
  </div>
  <div class="<?php echo $bodyClass; ?>">
<?php if ($wrapForm && stripos($filterBarHtml, '<form') === false) { ?>
    <form id="<?php echo $viewName; ?>FilterForm" class="zm-filter-form" method="get">
      <input type="hidden" name="view" value="<?php echo $viewName; ?>">
      <?php echo $filterBarHtml; ?>
    </form>
<?php } else { ?>
    <?php echo $filterBarHtml; ?>
<?php } ?>
  </div>
<?php if (!empty($resetId) || !empty($applyId)) { ?>
  <div class="p-3 border-top d-flex gap-2">
<?php if (!empty($resetId)) { ?>
    <button type="button" id="<?php echo validHtmlStr($resetId); ?>" class="btn btn-outline-secondary btn-sm flex-grow-1"><?php echo validHtmlStr(translate('Reset')); ?></button>
<?php } ?>
<?php if (!empty($applyId)) { ?>
    <button type="button" id="<?php echo validHtmlStr($applyId); ?>" class="btn btn-primary btn-sm flex-grow-1" data-bs-dismiss="offcanvas"><?php echo validHtmlStr(translate('Apply')); ?></button>
<?php } ?>
  </div>
<?php } ?>
</div>
