</main>
<?php
if (function_exists('getSidebarBottomHTML')) {
  getSidebarBottomHTML();
}
if ($pageOffcanvas !== '') {
  echo $pageOffcanvas;
}
echo $footerScriptsHtml;
?>
</body>
</html>
