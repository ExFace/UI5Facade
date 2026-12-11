# UI5 data table layout: wrapping rows, column widths and scrolling

This page describes how tables rendered by `sap.ui.table.Table` (`UI5DataTable`) size their columns and rows,
and why the facade has to help UI5 with that. The logic is implemented in
[`Facades/js/exfTableLayout.js`](../../../Facades/js/exfTableLayout.js). The PHP class `UI5DataTable` only generates
short calls into that file.

## Why this exists

Columns with `nowrap: false` wrap their text. A wrapped cell makes its row higher than the single line UI5 plans for.
`sap.ui.table.Table` calculates the number of visible rows and its scroll range from **one common row height**. If the
real rows are higher than UI5 assumes:

- the rendered rows exceed the container, but UI5 considers all rows visible and shows **no scrollbar** - the lower
  rows (or the lower part of tall rows) cannot be reached,
- after a column was narrowed (and the rows became higher) the table did not fill its container anymore,
- column widths depended on timing: columns were measured before UI5 had rendered the loaded data and ended up only
  as wide as their headers, or flickered between two widths while loading.

The layout logic measures the rendered cells, tells UI5 the real row height, keeps the scroll range consistent and
sizes automatic columns when the rendered rows are available.

## Where to find what

| Concern | Location |
|---|---|
| All client-side layout logic and the description of its state | [`Facades/js/exfTableLayout.js`](../../../Facades/js/exfTableLayout.js) |
| Generated calls (rowsUpdated handler, resize hooks, loader, busy indicator) | `UI5DataTable.php`: `buildJsPropertyRowsUpdated()`, `buildJsDataLoaderOnLoaded()`, `buildJsBusyIconShow()` |
| Tree tables (`sap.ui.table.TreeTable`) | `UI5DataTree::buildJsConstructorForTreeTable()` uses the same `rowsUpdated` handler |
| Tables, that must keep their row height (Gantt) | `UI5DataTable::hasAdjustableRowHeight()`, overridden by `UI5Gantt` |
| Controller method `resizeColumns`, extended by `UI5Gantt` | `UI5DataTable::buildJsUiTableColumnResize()` |
| Hint, if a table is expected to have wrapping rows | `UI5DataTable::hasFixedRowHeight()` |
| Regression tests | [`Tests/JavaScript/UI5DataTable*.test.mjs`](../../../Tests/JavaScript), [`Tests/PHPUnit/Unit/Facades/Elements/UI5DataTableLayoutTest.php`](../../../Tests/PHPUnit/Unit/Facades/Elements/UI5DataTableLayoutTest.php) |

## Flow

```mermaid
sequenceDiagram
    participant Loader as Data loader (generated JS)
    participant Table as sap.ui.table.Table
    participant Layout as exfTableLayout

    Loader->>Table: new rows in the model
    Loader->>Layout: countDataLoad(), prepareColumnSizing()
    Note over Layout: marks column sizing as pending, restores the row sample if needed,<br/>arms a late fallback timer (1 s)
    Table->>Table: renders the cells (asynchronously)
    Table->>Layout: rowsUpdated -> onRowsUpdated()
    alt column sizing pending
        Layout->>Table: resizeColumns() - autoResize() per column, caption check, min/max width
        Layout->>Layout: update() once more after the resize
    end
    Layout->>Table: fixRowHeight(): rowHeight, minAutoRowCount, filler height
    Table-->>Layout: rowsUpdated (caused by the new properties) - settles, because unchanged values are not set again
    Note over Layout: container, header or table resize -> update()
```

## Row height

`fixRowHeight()` runs on every `rowsUpdated` event and on every resize of the container, the table or a
DynamicPage header:

1. It measures the highest rendered cell control (including margins) - UI5 virtualizes rows, so only rendered cells
   can be measured. The **largest height is kept** as long as the data and the column layout stay the same. Otherwise
   a tall row, that leaves the DOM because the visible row count shrank, would let the height shrink again and the row
   would come back: the table would alternate between two states.
2. It sets `rowHeight` (and a fixed `columnHeaderHeight`) to that height and reduces `minAutoRowCount` to the number of
   **complete rows** fitting into the container. UI5 then shows a scrollbar if there are more rows.
3. The space left below the last complete row stays inside the table (min-height of the row container, vertical
   scrollbar extended by the same amount, its native scroll range unchanged). The horizontal scrollbar stays at the
   bottom of the container and the last row is still reachable.

The measurement is discarded if the data is new (different rows array, row count or load counter - a loader may update
the array in place) or if the table width or the visible columns changed, so the height can shrink again.

The PHP method `hasFixedRowHeight()` is only a hint: tables without any wrapping column are left untouched, unless the
real UI5 templates wrap at runtime (e.g. a wrapping column was made visible via the configurator).

Some tables must keep the row height UI5 gives them. `UI5Gantt` draws the chart rows with a fixed height next to the
tree table, so it returns FALSE in `hasAdjustableRowHeight()`. Its table only gets the column widths, the row height
correction and the filler below the rows are skipped.

## Column widths

Column widths are measured on the **rendered DOM cells** by `Column.autoResize()`. Because UI5 renders new cells
asynchronously, `resizeColumns()` waits until `rowsUpdated` reports rendered data rows (not the empty table) and the
table is visible. A timer 1 second after the load is only a safety net; if it has to resize, the next update measures
once more, because the timer cannot know whether rendering was complete.

- `autoResize()` adds too little padding for header captions. The caption check widens the column in the **same task**,
  so the browser only paints the final width (no flickering). If a caption does not fit, its abbreviation is used.
- Columns the user resized manually keep their saved width and are not auto-resized.
- Before measuring, the original row sample is restored, otherwise only the few rows rendered after a height correction
  would be measured. This briefly collapses the rows, so the table shows its busy indicator until the corrected row
  height is stable. A new data request keeps its own indicator.
- Errors during the resize must not leave the table in the "auto-resizing" state (`_exfIsAutoResizing`), because the
  layout updater skips all updates while it is set. This is why the resize phase ends in a `finally` block.
- For apps running on UI5 older than 1.125 (no `Column.autoResize()`), `Table.autoResizeColumn()` is used.
- `UI5Gantt` wraps the controller method `resizeColumns` to fit the split between table and chart once the columns are
  final. If the optimizer postponed the resize (rows not rendered yet), the wrapper does not wait for it, because it
  ignores further calls while waiting and would swallow the retry of the next `rowsUpdated` event.

## State

All state of a table lives in **one** object stored in the custom data of the control under `_exfLayoutState`.
Every field is described at the top of `exfTableLayout.js` (`ExfTableLayoutState`). Other code does not read these
fields, but asks `exfTableLayout.isAutoResizing()` and `exfTableLayout.isColumnSizingPending()`. The only other key is
the custom data flag `_exfIsAutoResizing`, which is a contract with code that must not depend on the module:
`exfSetupManager.js` reads it directly to ignore automatic resizes of the `columnResize` event.

## UI5 internals this relies on

UI5 does not provide an API for variable row heights in `sap.ui.table.Table`. The following internals are used and
need to be re-checked after every UI5 update (see also [UI5_modifications.md](../UI5_modifications.md)):

- `VisibleRowCountMode.Auto` with `minAutoRowCount`, `rowHeight` and `columnHeaderHeight`; the `rowsUpdated` event
  (available since UI5 1.86),
- in Auto mode UI5 gives the table root `height: 0px` and lets its children overflow - the available height is
  therefore calculated from `scrollHeight`,
- the DOM areas `tableCCnt` (row container, inline `height` set by UI5) and `vsb` (vertical scrollbar, inline
  `max-height`), accessed via `getDomRef()`,
- the CSS classes `sapUiTableCCnt`, `sapUiTableContentRow`, `sapUiTableRowHidden` (rows without binding context),
  `sapUiTableCellInner` and `sapUiTableHeaderRow`,
- `Column.autoResize()` (since 1.125) and, for older versions, `Table.autoResizeColumn()`,
- `sap.ui.core.ResizeHandler` and the `bIsDestroyed` flag of destroyed controls.

If a UI5 update breaks the layout, these are the first places to look.

## Known limitations

- All rows get the height of the highest cell. UI5 only knows one common row height.
- A single row can still be higher than the whole table. Display cells are limited to
  `WIDGET.DATATABLE.MAX_TEXT_LINES_PER_CELL` lines, but a `Text` cell widget with `nowrap: false` renders a
  `sap.m.FormattedText`, which has no line limit.
- UI5 scrolls the mouse wheel in steps of the **theme's** default row height (33px). With higher rows one notch
  scrolls several rows.
- The column sizing of a table stays **pending** as long as UI5 does not render data rows for the loaded model
  (see `bColumnsResizePending`). While it is pending, the row-height correction waits too, because it would
  measure with column widths that are about to change. The fallback timer (1 s after the load) tries only once,
  but every later `rowsUpdated` or resize event tries again, and a hidden table keeps the request until it is
  shown. The request therefore only stays open if the model has rows, the table is visible and UI5 never renders
  or reports them. Then there is nothing to measure anyway, and the sizing and the correction start with the
  first rendered rows. This case was not observed. If a table stays at header-width columns or too high rows
  after loading, check `exfTableLayout.isColumnSizingPending(oTable)` and whether `rowsUpdated` fires at all.
- Tables with very high wrapping cells in narrow columns are best fixed in the model: give short values (type,
  number, date) automatic or fixed widths with `nowrap: true` and use percentages only for long texts.
