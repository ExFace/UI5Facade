# Modifications to UI5 libraries

As of version 1.82

## Global modifications

### Removed `PasteEventFix`

By default UI5 includes a "fix" to standardize paste events in `sap/ui/events/PasteEventFix.js`. This cancelles the original event a replaces it by a new one. 
This causes problems with some Browsers however, as they do not allow programmatically generated paste events for security reasons.

This "fix" was removed because it prevented pasting into jSpreadsheet/jExcel in Firefox. Also commented out the contents of the closure in various preload 
files - see `sap/ui/events/PasteEventFix.js`.

Also commented out the contents of the closure in the preload files
- sap-ui-core.js
- sap-ui-core-nojQuery.js
- sap-ui-integration.js
- sap-ui-integration-nojQuery.js

Commenting out the contents instead of the entire predefine statement is important as otherwise UI5 would attempt to load the file separately resulting in 
a sync request breaking offline startup of the entire app.

#### Update to version 1.144

The `PasteEventFix` removal described above is still needed for UI5 1.144 and was added back in after the update.

## sap.ui.table

### Prevent column focus on auto-column-width in `sap.ui.table.Table`

**Status as of UI5 1.144: no longer needed and not applied anymore.**

The facade now uses `sap.ui.table.Column#autoResize()` (available since UI5 1.125) to optimize column
widths - see `UI5DataTable::buildJsUiTableColumnResize()`. Its code path (`Column#autoResize()` >
`ColumnUtils.resizeColumn()` > `ColumnUtils._performResize()`) does not set the focus, so the column is
not scrolled into view anymore. The UI5 files were replaced by the updates to 1.136 and 1.144 without
re-applying this modification: `sap/ui/table/extensions/Pointer-dbg.js` and `sap/ui/table/library-preload.js`
contain no commented-out `focus()` call.

The deprecated `Table#autoResizeColumn()` is only used as a fallback if an app runs on a UI5 version
older than 1.125. In those versions it still calls `oColumn.focus()` after resizing (in
`ColumnResizeHelper._resizeColumn()` of `sap/ui/table/extensions/Pointer.js`), which may scroll the table
or page. Note, that it expects the index among the visible columns, not `Table#indexOfColumn()`.

#### History

Before UI5 1.125, `oTable.autoResizeColumn()` set the focus to the column, so it was scrolled into view.
After a number of workaround attempts, a hack of UI5 solved the problem. Previous attempts included:

- cancelling the focus event (did not work because focus is given programmatically), 
- applying focusInfo with preventScroll:true (did not work at all),
- scrolling back to previous positions inside the table scroller and eventually a page container - worked, but cause flickering due to quick down and up scrolling.
- eventually the focus() call was simply commented out in `sap/ui/table/library-preload.js` and `sap/ui/table/extensions/Pointer-dbg.js`

If a future UI5 version sets the focus during `Column#autoResize()` again, this modification will need to
be re-applied to the corresponding files.

