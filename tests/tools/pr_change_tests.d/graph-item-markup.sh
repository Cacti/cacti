run_probe RrdInfoHtmlEscape.php RrdInfoHtmlEscape
run_probe GraphItemsListMarkup.php GraphItemsListMarkup
if [[ -f tests/fixtures/Core/GraphItemLabelMarkup.php ]]; then
	run_probe GraphItemLabelMarkup.php graph-item-label-aggregate label '<em>Literal label</em>'
	run_probe GraphItemLabelMarkup.php graph-item-label-graph graph '<em>Literal label</em>'
fi
