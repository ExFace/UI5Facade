# UI5 facade tests

## Table layout (wrapping rows, column widths, scrolling)

The layout logic of `sap.ui.table.Table` lives in [`Facades/js/exfTableLayout.js`](../Facades/js/exfTableLayout.js) and is
described in [DataTable_layout.md](../Docs/developer_docs/Facade_elements/DataTable_layout.md). The JavaScript
tests load that file directly and replace the browser (jQuery, UI5, timers) by mocks. Run them with Node.js:

```powershell
node --test Tests\JavaScript\UI5DataTableRowHeight.test.mjs Tests\JavaScript\UI5DataTableLayout.test.mjs Tests\JavaScript\UI5DataTableAutoHeight.test.mjs Tests\JavaScript\UI5DataTableFillHeight.test.mjs
```

| Test file | Covers |
|---|---|
| `UI5DataTableRowHeight.test.mjs` | Container-height limits, repeated row updates without changing properties again, changing content heights, fractional heights, tables initially hidden in a tab |
| `UI5DataTableAutoHeight.test.mjs` | UI5's intentional zero-height table root, wrapping templates that the widget model classified as fixed-height, wrapping columns enabled after the first render, reloads into the same rows array and rows added or removed in place (the height can shrink again) |
| `UI5DataTableFillHeight.test.mjs` | Unused space below complete rows stays inside the table without stretching rows or changing the native scroll range, fixed rows, missing UI5 inline sizes (no invalid values are written), parent resize hooks |
| `UI5DataTableLayout.test.mjs` | Column sizing and the layout updater, see below |

The layout cases check:

- Column sizing is deferred until the table is visible and UI5 shows the rendered data rows, never while the DOM still
  shows the empty table. The loader timer is only a late fallback: if it has to resize, the layout update directly
  following that resize measures once more.
- Height measurements are discarded after column or container width changes, and kept during virtualization.
- Before column sizing, rows are only collapsed if a visible column has an automatic width and the row height or count
  was changed before. The table stays busy until the corrected height is stable. A new data request keeps its own busy
  indicator, and timers of a destroyed table do nothing.
- Caption checks run in the same task as `autoResize()` and use the new width property, so only the final width is
  painted. Widths in other units than pixels are not misread. Manually resized columns are not auto-resized.
- Fallback to `Table.autoResizeColumn()` (with the index among the visible columns) for UI5 versions without
  `Column.autoResize()`, and an error during the resize does not block later layout updates.
- The public state queries `isAutoResizing()` and `isColumnSizingPending()` reflect the resize phase.
- Tables that must keep their row height (option `bAdjustRowHeight: false`, used by the Gantt) only get column widths.

The PHP side is covered by
[`PHPUnit/Unit/Facades/Elements/UI5DataTableLayoutTest.php`](PHPUnit/Unit/Facades/Elements/UI5DataTableLayoutTest.php):
generated calls, `auto_column_width: false`, cancelling the layout busy state, resize hooks only for tables with
adjustable row height (not for `UI5Gantt`), registering them only once, and the `rowsUpdated` wiring of the `UI5DataTree` TreeTable. Run it with:

```powershell
phpunit --configuration phpunit.xml.dist --testsuite unit --filter UI5DataTableLayoutTest
```

## Widget setup storage

Serve the installation's `vendor/` directory on a loopback-only static server and open
[`JavaScript/SetupStorage.html`](JavaScript/SetupStorage.html). Run this in the browser console:

```javascript
await (await import('./UI5SetupStorage.mjs')).runUI5SetupStorageRegression()
```

The test uses a temporary database and covers installation isolation, legacy import, resets,
concurrent operations and transaction rollback without touching existing preferences.
