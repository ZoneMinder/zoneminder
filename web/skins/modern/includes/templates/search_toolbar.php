<div class="<?php echo validHtmlStr($classes); ?>">
  <input type="text" id="quickSearch" class="form-control form-control-sm zm-search-input" placeholder="<?php echo validHtmlStr($placeholderText); ?>">
  <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" id="btnTableRefresh" title="<?php echo validHtmlStr(translate('Refresh')); ?>">
    <i class="material-icons md-18">refresh</i>
  </button>
  <?php echo $extraHtml; ?>
</div>
