;(function (global, factory) {
  typeof exports === 'object' && typeof module !== 'undefined' ? module.exports = factory() :
      typeof define === 'function' && define.amd ? define(factory()) :
          global.exfTableLayout = factory()
}(this, (function () { 'use strict';

  /**
   * Layout logic for tables rendered by `sap.ui.table.Table`: column widths, row heights and scrolling.
   *
   * ## Why this exists
   *
   * Columns with `nowrap: false` wrap their text, so rows become higher than the single line UI5 plans
   * for. `sap.ui.table.Table` calculates its visible row count and its scroll range from ONE common
   * row height. If wrapped cells make the rows higher without UI5 knowing it, the rendered rows exceed
   * the container: the table shows no scrollbar although not all rows fit, and the lower rows (or the
   * lower part of tall rows) cannot be reached. This module measures the rendered cells and tells UI5
   * the real row height, keeps the scroll range consistent and sizes automatic columns correctly.
   * See `Docs/developer_docs/Facade_elements/DataTable_layout.md` for the flow and the UI5 internals
   * this relies on.
   *
   * ## How it is used
   *
   * The PHP class `UI5DataTable` generates only short calls into this module:
   *
   * - `countDataLoad()` and `prepareColumnSizing()` run after every data load,
   * - `onRowsUpdated()` is the `rowsUpdated` handler of the table and installs the layout updater,
   * - `update()` is called by the resize hooks of the table (container, DynamicPage header),
   * - `resizeColumns()` is the body of the controller method `resizeColumns` (`UI5Gantt` wraps it),
   * - `cancelBusy()` is called whenever the table is set busy by regular data loading.
   *
   * ## State
   *
   * All state lives in ONE plain object per table control, see {@link ExfTableLayoutState}. It is stored
   * in the custom data of the control under the key `_exfLayoutState` and created on first access
   * by `getState()`. Other code must not read the fields of the state directly: use `isAutoResizing()`
   * and `isColumnSizingPending()` instead.
   *
   * The only other key is the custom data flag `_exfIsAutoResizing`. It is set while columns are being
   * resized and is a public contract with code, that must not depend on this module: `exfSetupManager`
   * reads the flag directly to ignore automatic resizes. Code that can use this module (the `columnResize`
   * event of the table, `UI5Gantt`) calls `isAutoResizing()`.
   *
   * @typedef {Object} ExfTableLayoutState
   *
   * @property {?number} iMinRowsOriginal
   * The `minAutoRowCount` configured when the table was created. `null` until the first row-height
   * correction ran. It is the upper limit for the visible row count and is restored when more rows fit
   * again. A value other than `null` also means "the correction ran on this table before".
   *
   * @property {?Array} aRowsMeasured
   * The rows array the current row height was measured for. Together with `sDataKey` it identifies the
   * data: as long as both stay the same, the largest measured height is kept.
   *
   * @property {?string} sDataKey
   * Row count and load counter at the time of the last measurement. Detects new data even if a loader
   * changes the existing rows array in place.
   *
   * @property {?string} sLayoutKey
   * Table width and visible columns with their widths at the time of the last measurement. A change
   * means, that texts wrap differently, so the measured row height is discarded.
   *
   * @property {number} iLoadCount
   * Number of completed data loads. Part of `sDataKey`.
   *
   * @property {boolean} bColumnsResizePending
   * A load requested the automatic column widths, but they were not applied yet. Column widths can only
   * be measured on rendered cells, so this stays `true` while the table is hidden, already resizing or
   * does not show the loaded rows yet. The next layout update retries.
   *
   * @property {boolean} bColumnsResizeVerify
   * Set after the fallback timer applied the column widths. The layout update directly following that
   * resize measures the columns once more, because the timer cannot know whether rendering was
   * complete. It is consumed by that update.
   *
   * @property {?function} fnEndBusy
   * Ends the busy state shown while rows are collapsed for column sizing. `null` if no such state is
   * pending, so it also tells whether the table is busy because of a layout update.
   *
   * @property {?number} iBusyTimer
   * Timer id of the safety timeout, that calls `fnEndBusy` in any case.
   *
   * @property {?{bAdjustRowHeight: boolean, bFixedRowHeightHint: boolean, fnResizeColumns: function}} oOptions
   * Options from PHP, given to `onRowsUpdated()`. `null` until the first `rowsUpdated` event: as long as
   * it is `null`, `update()` does nothing.
   * - `bAdjustRowHeight` - FALSE if the row height must not be changed, e.g. because the rows of a Gantt
   * chart next to the table must stay aligned. Only the column widths are optimized then.
   * - `bFixedRowHeightHint` - the widget model says, no column wraps. Only a hint: the actual UI5
   * templates decide at runtime.
   * - `fnResizeColumns` - starts the column optimizer via the controller method. It is a callback
   * because subclasses (e.g. `UI5Gantt`) extend that controller method.
   *
   * @property {?string} sResizeHandlerId
   * Registration id of the `sap.ui.core.ResizeHandler` on the table. UI5 removes it with the control.
   */
  var STATE_KEY = '_exfLayoutState';

  /**
   * Delay of the fallback column resize in case no `rowsUpdated` event follows a load.
   * @type {number}
   */
  var COLUMN_RESIZE_FALLBACK_MS = 1000;

  /**
   * Maximum time the table stays busy while its rows are collapsed for column sizing.
   * @type {number}
   */
  var BUSY_TIMEOUT_MS = 1000;

  /**
   * Returns the layout state of a table, creating it on first access.
   *
   * @param {sap.ui.table.Table} oTable
   * @returns {ExfTableLayoutState}
   */
  function getState(oTable) {
    var oState = oTable.data(STATE_KEY);
    if (! oState) {
      oState = {
        iMinRowsOriginal: null,
        aRowsMeasured: null,
        sDataKey: null,
        sLayoutKey: null,
        iLoadCount: 0,
        bColumnsResizePending: false,
        bColumnsResizeVerify: false,
        fnEndBusy: null,
        iBusyTimer: null,
        oOptions: null,
        sResizeHandlerId: null
      };
      oTable.data(STATE_KEY, oState);
    }
    return oState;
  }

  /**
   * Key of the custom data flag, that is set while the columns of a table are being resized.
   *
   * `exfSetupManager.js` reads the flag by this literal name to stay independent of this module. Change
   * the key in both files together.
   *
   * @type {string}
   */
  var AUTO_RESIZING_KEY = '_exfIsAutoResizing';

  /**
   * Tells if the columns of the table are currently being resized automatically.
   *
   * While this is the case, the `columnResize` event of the table must not treat the new widths as manual
   * ones and the layout updater does nothing.
   *
   * @param {sap.ui.table.Table} oTable
   * @returns {boolean}
   */
  function isAutoResizing(oTable) {
    return oTable.data(AUTO_RESIZING_KEY) === true;
  }

  /**
   * Tells if a data load requested the automatic column widths, but they were not applied yet.
   *
   * This is the case while the table is hidden, already resizing or does not show the loaded rows yet. The
   * next layout update retries, so callers waiting for final column widths must wait for this to be FALSE.
   *
   * @param {sap.ui.table.Table} oTable
   * @returns {boolean}
   */
  function isColumnSizingPending(oTable) {
    return getState(oTable).bColumnsResizePending === true;
  }

  /**
   * Tells if the table was destroyed, e.g. because its dialog was closed while a timer was running.
   *
   * `bIsDestroyed` is set by `sap.ui.base.ManagedObject#destroy()`. It is read directly because
   * `isDestroyed()` does not exist in all UI5 versions the facade can run on.
   *
   * @param {?sap.ui.table.Table} oTable
   * @returns {boolean}
   */
  function isDestroyed(oTable) {
    return ! oTable || oTable.bIsDestroyed === true;
  }

  /**
   * Counts a completed data load.
   *
   * The row-height correction combines this counter with the row count to detect new data even if
   * the loader updated the rows array in place.
   *
   * @param {sap.ui.table.Table} oTable
   */
  function countDataLoad(oTable) {
    getState(oTable).iLoadCount++;
  }

  /**
   * Shows the busy indicator while the rows are collapsed for column sizing.
   *
   * `update()` ends the busy state as soon as the row height is stable again. A timeout ends it in
   * any case, e.g. if no further `rowsUpdated` event occurs. Hidden tables do not show the collapse,
   * so they do not get an indicator.
   *
   * @param {sap.ui.table.Table} oTable
   */
  function startBusy(oTable) {
    var oState = getState(oTable);
    clearTimeout(oState.iBusyTimer);
    if (! oTable.$().is(':visible')) {
      oState.fnEndBusy = null;
      return;
    }
    var fnEndBusy = function() {
      clearTimeout(oState.iBusyTimer);
      oState.fnEndBusy = null;
      // The table may be gone after the timeout, e.g. if its dialog was closed meanwhile
      if (! isDestroyed(oTable)) {
        oTable.setBusy(false);
      }
    };
    oState.fnEndBusy = fnEndBusy;
    oState.iBusyTimer = setTimeout(fnEndBusy, BUSY_TIMEOUT_MS);
    oTable.setBusyIndicatorDelay(0).setBusy(true);
  }

  /**
   * Takes over a busy state started for a layout update.
   *
   * If a new busy phase starts meanwhile (e.g. the next data request), the automatic end must not
   * hide its indicator. The new phase therefore cancels the pending automatic end. Called by
   * `UI5DataTable::buildJsBusyIconShow()` before the table is set busy.
   *
   * @param {?sap.ui.table.Table} oTable
   */
  function cancelBusy(oTable) {
    if (isDestroyed(oTable)) {
      return;
    }
    var oState = getState(oTable);
    if (oState.fnEndBusy) {
      clearTimeout(oState.iBusyTimer);
      oState.fnEndBusy = null;
    }
  }

  /**
   * Prepares the column sizing after data was loaded.
   *
   * - Marks the column resize as pending. `update()` performs it as soon as UI5 reports the rendered
   * rows (`rowsUpdated`).
   * - Restores the sample of rows: `Column.autoResize()` measures the cells rendered at that moment.
   * A previous row-height correction reduced the visible row count, so column sizing would only see
   * a few short rows. The reset briefly collapses all rows, so it is only done if really needed:
   *   - the row-height correction ran before (otherwise nothing was changed),
   *   - there is data and at least one visible column with automatic width (otherwise no column
   *   will be measured),
   *   - the current row height or row count differs from the original setup.
   * While the rows are collapsed, the table is busy (see `startBusy()`).
   * - Arms the fallback timer.
   *
   * Column widths are measured on the rendered DOM cells (see `Column.autoResize()`), but UI5 renders
   * new cell contents asynchronously after the model changed. Therefore the regular trigger is the
   * `rowsUpdated` event, which UI5 fires once the cell contents are updated. The timer is only a late
   * safety net in case no such event follows. A short fixed delay used to race with rendering: if it
   * won, the columns were measured with empty cells and became only as wide as their headers.
   *
   * If the timer has to resize, the layout update directly following that resize measures once more
   * (see `bColumnsResizeVerify`), because the timer cannot know whether rendering was complete. That
   * update is used on purpose, and not a later `rowsUpdated` event: the row-height correction has not
   * reduced the rendered row count yet, so both measurements see the same sample of rows.
   *
   * @param {sap.ui.table.Table} oTable
   * @param {function(sap.ui.table.Table)} fnResizeColumns Starts the column optimizer via the controller method
   */
  function prepareColumnSizing(oTable, fnResizeColumns) {
    var oState = getState(oTable);
    oState.bColumnsResizePending = true;

    var aRowsLoaded = oTable.getModel().getProperty('/rows');
    var bHasAutoWidthColumns = oTable.getColumns().some(function(oColumn) {
      var oWidth = oColumn.data('_exfWidth');
      return oColumn.getVisible() && oWidth && oWidth.auto === true;
    });
    if (oState.iMinRowsOriginal !== null
      && bHasAutoWidthColumns && aRowsLoaded && aRowsLoaded.length > 0
      && (oTable.getMinAutoRowCount() < oState.iMinRowsOriginal || oTable.getRowHeight() > 0)) {
      oTable.setMinAutoRowCount(oState.iMinRowsOriginal);
      oTable.setRowHeight(0);
      startBusy(oTable);
    }

    setTimeout(function() {
      if (isDestroyed(oTable) || oState.bColumnsResizePending !== true) {
        return;
      }
      fnResizeColumns(oTable);
      if (oState.bColumnsResizePending === false) {
        oState.bColumnsResizeVerify = true;
      }
    }, COLUMN_RESIZE_FALLBACK_MS);
  }

  /**
   * The `rowsUpdated` handler of the table.
   *
   * Stores the options from PHP, installs one resize handler on the control, which UI5 removes when
   * destroying it, and updates the layout. Unlike `rowsUpdated` alone, the resize handler also detects
   * a previously hidden table becoming visible without changing its row count.
   *
   * @param {sap.ui.table.Table} oTable
   * @param {{bAdjustRowHeight: boolean, bFixedRowHeightHint: boolean, fnResizeColumns: function}} oOptions
   */
  function onRowsUpdated(oTable, oOptions) {
    var oState = getState(oTable);
    oState.oOptions = oOptions;
    if (! oState.sResizeHandlerId) {
      oState.sResizeHandlerId = sap.ui.core.ResizeHandler.register(oTable, function() {
        update(oTable);
      });
    }
    update(oTable);
  }

  /**
   * Updates column widths and wrapping row heights after rendering, becoming visible or resizing.
   *
   * Does nothing until `onRowsUpdated()` provided the options, while the table is hidden or has no
   * width, and while the columns are being resized (`_exfIsAutoResizing`). The row height is only
   * adjusted if the option `bAdjustRowHeight` is not FALSE.
   *
   * @param {?sap.ui.table.Table} oTable
   */
  function update(oTable) {
    if (isDestroyed(oTable)) {
      return;
    }
    var oState = getState(oTable);
    var oOptions = oState.oOptions;
    if (! oOptions) {
      return;
    }
    var jqTable = oTable.$();
    if (! jqTable.is(':visible') || ! jqTable.innerWidth() || isAutoResizing(oTable)) {
      return;
    }

    // Resize columns if a load requested it. Also re-check once if the fallback timer resized
    // before: only this update is guaranteed to see the rendered loaded data.
    if (oState.bColumnsResizePending === true || oState.bColumnsResizeVerify === true) {
      oState.bColumnsResizeVerify = false;
      oOptions.fnResizeColumns(oTable);
      return;
    }

    // Some tables must keep the row height given by UI5 (e.g. next to a Gantt chart)
    if (oOptions.bAdjustRowHeight === false) {
      return;
    }

    // Column settings and table width identify a new wrapping layout. Do not use the inner cell
    // widths: showing the vertical scrollbar changes those too and must not restart the
    // virtualization loop.
    var sLayoutKey = jqTable.innerWidth() + '|' + oTable.getColumns()
      .filter(function(oColumn) { return oColumn.getVisible(); })
      .map(function(oColumn) { return oColumn.getId() + ':' + oColumn.getWidth(); })
      .join('|');
    if (oState.sLayoutKey !== sLayoutKey) {
      oState.sLayoutKey = sLayoutKey;
      oState.aRowsMeasured = null;
    }

    var iRowHeightBefore = oTable.getRowHeight();
    var iMinRowsBefore = oTable.getMinAutoRowCount();
    fixRowHeight(oTable, oOptions.bFixedRowHeightHint);

    // The loader may have shown the busy indicator to hide the collapsed rows during column
    // sizing. End it once the correction changes nothing anymore: the layout is final.
    if (oState.fnEndBusy
      && oTable.getRowHeight() === iRowHeightBefore
      && oTable.getMinAutoRowCount() === iMinRowsBefore) {
      oState.fnEndBusy();
    }
  }

  /**
   * Fits wrapping rows to their rendered content and the available container height.
   *
   * The Auto row-count mode needs a common row height and a minimum row count that fits the
   * container. Otherwise wrapped cells can extend beyond the visible area while UI5 still considers
   * all data rows visible and shows no scrollbar. Normally called by `update()`.
   *
   * Only rendered cells can be measured because the table virtualizes its rows. The function
   * therefore keeps the largest measured height for the current data. New data is detected by the
   * rows array reference, the row count and a counter of completed loads, so the height can also
   * shrink if a loader updates the existing rows array in place. Invalidating the measurement after
   * a column/table width change (see `update()`) allows the height to shrink again as well.
   *
   * Unused space below the complete rows remains inside the table, keeping the horizontal scrollbar
   * at the container bottom without stretching row content (see `fillAvailableHeight()`).
   *
   * Applying a new height or minimum row count can cause another `rowsUpdated` event. Properties
   * are only changed when their values differ to let these updates settle.
   *
   * @param {sap.ui.table.Table} oTable
   * @param {boolean} bFixedRowHeightHint TRUE if the widget model says, that no column wraps. This is
   * only an initial hint: the actual UI5 templates can wrap even when the widget model was classified
   * as fixed-height.
   */
  function fixRowHeight(oTable, bFixedRowHeightHint) {
    var oState = getState(oTable);

    // Do not omit the correction based on PHP widget metadata alone. The generated UI5 templates
    // and the user's visible column selection determine whether text actually wraps at runtime.
    // Keep ordinary fixed-height tables unchanged, but also handle wrapping templates that the
    // initial widget-level check did not recognize.
    if (bFixedRowHeightHint === true && oState.iMinRowsOriginal === null
      && ! oTable.getColumns().some(function(oColumn) {
        var oTemplate = oColumn.getTemplate();
        return oColumn.getVisible() && oTemplate
          && typeof oTemplate.getWrapping === 'function'
          && oTemplate.getWrapping();
      })) {
      return;
    }

    var jqTable = oTable.$();
    // Hidden tabs and collapsed carousel panes have no usable layout dimensions.
    // Defer measurement until a later update runs with the table visible.
    if (! jqTable.is(':visible')) {
      return;
    }

    // Preserve the configured minimum as an upper limit, not the reduced value from a previous
    // measurement. It is stored in the state of the control, so it survives DOM replacement during
    // rerendering and can be restored when more rows fit.
    if (oState.iMinRowsOriginal === null) {
      oState.iMinRowsOriginal = oTable.getMinAutoRowCount();
    }
    var iRowCntOrig = oState.iMinRowsOriginal;

    // Use the rendered header as the baseline height. UI5 height properties exclude the one-pixel
    // row border and require integer pixel values.
    var iHeaderHeight = Math.ceil(jqTable.find('.sapUiTableHeaderRow').height()) - 1;
    var aRows = oTable.getModel().getProperty('/rows');

    // Reducing the visible row count can remove the tallest row from the DOM. Shrinking immediately
    // afterwards would render that row again and could alternate endlessly between growing and
    // shrinking. Keep the largest height as long as the data and layout stay the same.
    // The data counts as new if any of these changed:
    // - the rows array reference (the loader replaced the data),
    // - the row count (rows were appended or removed in place),
    // - the load counter (a reload filled the same array in place).
    // Invalidating the cached array reference after a width change also starts a fresh measurement.
    var sDataKey = (aRows ? aRows.length : 0) + '|' + oState.iLoadCount;
    var bSameData = oState.aRowsMeasured === aRows && oState.sDataKey === sDataKey;
    var iRowHeightPrevious = bSameData ? oTable.getRowHeight() : 0;
    oState.aRowsMeasured = aRows;
    oState.sDataKey = sDataKey;

    // Measure the actual cell controls, not their UI5 wrappers: those wrappers may already be
    // constrained by the previous row height. Include margins and round up so fractional content
    // heights do not get clipped.
    var iRowHeightMax = Math.ceil(Math.max(
      iHeaderHeight,
      iRowHeightPrevious,
      ...jqTable.find('.sapUiTableContentRow .sapUiTableCellInner > *').map(function() {
        return $(this).outerHeight(true);
      }).get()
    ));

    // Auto row-count mode can deliberately give the table root height 0 while its children overflow
    // visibly. In that case outerHeight() is not the occupied height: use scrollHeight, as UI5 Auto
    // mode does. Otherwise the entire current row allocation would incorrectly be counted as extra
    // free space and the minimum row count stays too high.
    var iTableHeight = jqTable.outerHeight() || jqTable.prop('scrollHeight');

    // Subtract the non-row area from the parent height. Adding the current row-container height
    // back leaves the space available for the new rows.
    var domRowContainer = oTable.getDomRef('tableCCnt');
    var jqRowContainer = $(domRowContainer);
    var iAvailableHeight = jqTable.parent().height() - iTableHeight + jqRowContainer.outerHeight();

    // Count only complete rows, including their one-pixel borders. Never exceed the original
    // minimum, but keep at least one row even in a very small pane. Lowering this minimum lets Auto
    // mode reduce the visible row count and enables UI5's scrollbar when more data rows exist than
    // fit in the viewport.
    var iMinRows = Math.max(1, Math.min(iRowCntOrig, Math.floor(iAvailableHeight / (iRowHeightMax + 1))));

    // Without an explicit header height, UI5 can also enlarge the header when rowHeight grows.
    // Keep the header independent of the wrapped data rows.
    if (oTable.getColumnHeaderHeight() !== iHeaderHeight) {
      oTable.setColumnHeaderHeight(iHeaderHeight);
    }

    // These setters can trigger another render and rowsUpdated event. Avoid redundant changes so
    // that recalculation with the same layout is stable.
    if (oTable.getMinAutoRowCount() !== iMinRows) {
      oTable.setMinAutoRowCount(iMinRows);
    }
    if (oTable.getRowHeight() !== iRowHeightMax) {
      oTable.setRowHeight(iRowHeightMax);
    }

    fillAvailableHeight(oTable, domRowContainer, jqRowContainer, iAvailableHeight);
  }

  /**
   * Fills the space left after fitting complete rows without stretching those rows.
   *
   * UI5 sets the allocation of the rows as an inline content height of the row container; a separate
   * minimum height adds an empty area below them and keeps the horizontal scrollbar at the bottom of
   * the surrounding container. The vertical scrollbar is extended over the same empty area, while its
   * native scroll range stays the one UI5 calculated.
   *
   * @param {sap.ui.table.Table} oTable
   * @param {Element} domRowContainer DOM element `tableCCnt` containing the rows
   * @param {jQuery} jqRowContainer The same element wrapped by jQuery
   * @param {number} iAvailableHeight Height available for the row container including border and padding
   */
  function fillAvailableHeight(oTable, domRowContainer, jqRowContainer, iAvailableHeight) {
    // Subtract borders/padding because the row container uses content-box.
    var iRowContentHeight = Math.max(0, Math.floor(iAvailableHeight
      - (jqRowContainer.outerHeight() - jqRowContainer.height())));
    jqRowContainer.css('min-height', iRowContentHeight + 'px');

    // Extend the vertical track over the same empty area. UI5 calculates its logical scroll range
    // from the complete rows, not our larger viewport. Add the same amount to the scrollbar content
    // so its native range (scrollHeight - clientHeight) stays unchanged. Otherwise the last data
    // rows would once again become unreachable at the bottom.
    var domScrollbar = oTable.getDomRef('vsb');
    if (domScrollbar && domScrollbar.firstElementChild) {
      var fRowAllocation = parseFloat(domRowContainer.style.height);
      var fScrollbarHeight = parseFloat(domScrollbar.style.maxHeight);
      if (isFinite(fRowAllocation) && isFinite(fScrollbarHeight)) {
        var iEmptyHeight = Math.max(0, iRowContentHeight - fRowAllocation);
        domScrollbar.style.minHeight = (fScrollbarHeight + iEmptyHeight) + 'px';
        domScrollbar.firstElementChild.style.paddingBottom = iEmptyHeight + 'px';
      } else {
        // Without UI5's inline sizes the empty area cannot be derived safely. Remove a previous
        // extension from both elements together so the native scroll range stays the one
        // calculated by UI5.
        domScrollbar.style.minHeight = '';
        domScrollbar.firstElementChild.style.paddingBottom = '';
      }
    }
  }

  /**
   * Optimizes column widths of a table after data was loaded. This is not easy with `sap.ui.table.Table`.
   *
   * This is the body of the controller method `resizeColumns`. Only columns with automatic width
   * (`_exfWidth.auto`, i.e. `nowrap` and no fixed width) are measured. Columns with a fixed width get
   * that width, wrapping columns are not touched.
   *
   * ## When it runs
   *
   * `Column.autoResize()` measures the rendered DOM cells, not the model data. UI5 renders new cell
   * contents asynchronously, so measuring too early only considers the headers.
   * - `prepareColumnSizing()` marks a pending resize and `update()` performs it once UI5 reports the
   * updated rows. A fallback timer performs it if no such event follows.
   * - The resize stays pending while the table is hidden (inactive tab, collapsed pane), already
   * auto-resizing or the DOM still shows the empty table (all content rows marked with
   * `sapUiTableRowHidden`). It is retried by the next layout update.
   * - Empty data is not optimized and clears the pending request.
   *
   * ## How it works
   *
   * 1. `Column.autoResize()` sets the width of each visible automatic column to its widest rendered
   * cell. Columns without DOM element (e.g. the filler area right of the last column) are skipped,
   * as optimizing them would stretch other columns again.
   * 2. Columns resized manually by the user (`_exfCustomColWidth`) are not auto-resized, but get their
   * saved width right away. A deferred pass restores it again in case something else changed it.
   * 3. `autoResize()` adds too little padding for the header captions. `fResize()` widens a column if
   * its caption does not fit and applies `width_min` and `width_max`. It runs in the same task as
   * `autoResize()` and calculates with the new width property instead of the rendered width, so the
   * browser only paints the final width (no flickering). If a caption does not fit, its abbreviation
   * is used instead. The new caption must be rendered before it can be measured, so this case is
   * rechecked after a timeout.
   * 4. `_exfIsAutoResizing` is set during the resize, so the `columnResize` event does not store the
   * automatic widths as manual ones. Afterwards `update()` is called to adapt the row heights to the
   * new column widths.
   *
   * `Column.autoResize()` exists since UI5 1.125 and does not set the focus. Older UI5 versions focused
   * the column in `Table.autoResizeColumn()`, which scrolled it into view - see
   * `Docs/developer_docs/UI5_modifications.md`.
   *
   * @param {sap.ui.table.Table} oTable
   * @param {sap.ui.model.json.JSONModel} oModel
   */
  function resizeColumns(oTable, oModel) {
    var oState = getState(oTable);

    if (! oModel.getData().rows || oModel.getData().rows.length === 0) {
      oState.bColumnsResizePending = false;
      return;
    }

    // Retry after rendering or becoming visible instead of losing the resize request when data is
    // loaded inside an inactive tab or collapsed pane. Do not optimize collapsed tables (width 0),
    // as they would lead to very squished columns.
    var jqTable = oTable.$();
    var bVisible = jqTable.is(':visible') && jqTable.innerWidth() > 0;
    if (! bVisible || isAutoResizing(oTable)) {
      oState.bColumnsResizePending = true;
      return;
    }

    // UI5 measures the rendered DOM cells, not the model data. Right after a load, the model already
    // has rows while the DOM may still show the empty table: all content rows are then marked as
    // hidden (no binding context). Measuring now would only consider the column headers, so keep
    // the request pending until rowsUpdated reports the rendered data rows.
    if (jqTable.find('.sapUiTableCCnt .sapUiTableContentRow:not(.sapUiTableRowHidden)').length === 0) {
      oState.bColumnsResizePending = true;
      return;
    }

    oState.bColumnsResizePending = false;
    oTable.data(AUTO_RESIZING_KEY, true);  // set auto resize flag

    var bResized = false;
    var oInitWidths = {};

    // Sets a column to the width of its widest rendered cell. Column.autoResize() exists since UI5
    // 1.125 and is used by the UI5 version bundled with the facade. If an app runs on an older UI5,
    // fall back to the predecessor Table.autoResizeColumn(). That one focuses the column and may
    // scroll it into view, see Docs/developer_docs/UI5_modifications.md. It expects the index among
    // the VISIBLE columns, not indexOfColumn(): hidden columns in front would otherwise make it
    // resize the wrong column. If neither API exists, the column keeps its width.
    // Returns TRUE if a resize was started.
    var fnAutoResizeColumn = function(oCol) {
      if (typeof oCol.autoResize === 'function') {
        oCol.autoResize();
        return true;
      }
      if (typeof oTable.autoResizeColumn === 'function') {
        var iVisibleIdx = oTable.getColumns().filter(function(oColumn) {
          return oColumn.getVisible();
        }).indexOf(oCol);
        if (iVisibleIdx < 0) {
          return false;
        }
        oTable.autoResizeColumn(iVisibleIdx);
        return true;
      }
      return false;
    };

    // Everything below runs while _exfIsAutoResizing is set. An error must not leave that flag
    // behind: the layout updater skips every column and row height update while it is set, so a
    // single failure would disable both permanently. The finally block therefore always ends the
    // resize phase.
    try {

      oTable.getColumns().reverse().forEach(function(oCol) {
        var oWidth = oCol.data('_exfWidth');
        if (! oWidth || $('#' + oCol.getId()).length === 0) {
          return;
        }
        oInitWidths[oTable.indexOfColumn(oCol)] = $('#' + oCol.getId()).width();
        // Columns resized manually by the user keep their width. Do not auto-resize them first:
        // that would briefly show the measured width before the saved one is restored, which is
        // visible as flickering.
        if (oCol.data('_exfCustomColWidth')) {
          oCol.setWidth(oCol.data('_exfCustomColWidth'));
          return;
        }
        if (oCol.getVisible() === true && oWidth.auto === true) {
          bResized = fnAutoResizeColumn(oCol) || bResized;
        }
        if (oWidth.fixed) {
          oCol.setWidth(oWidth.fixed);
        }
      });

      if (bResized) {
        // Returns the width of the caption text itself. scrollWidth is not enough: if the text fits,
        // it equals the width of the label box, not of the text. A Range measures the rendered text
        // independently of the column width. If the text overflows, scrollWidth is the full text
        // width as well.
        var fnGetTextWidth = function(domLabel) {
          var oRange = domLabel.ownerDocument.createRange();
          oRange.selectNodeContents(domLabel);
          var iTextWidth = Math.round(oRange.getBoundingClientRect().width);
          if (domLabel.scrollWidth > domLabel.clientWidth) {
            iTextWidth = Math.max(iTextWidth, domLabel.scrollWidth);
          }
          return iTextWidth;
        };

        // Makes sure the caption fits and applies min/max widths after autoResize().
        // autoResize() only sets the new width property: UI5 renders it into the DOM
        // asynchronously. This function therefore calculates with the width property instead of the
        // rendered column width. Caption text width and cell padding (rendered column width minus
        // label width) do not depend on the column width, so they can be measured on the current
        // DOM. This allows to run directly after autoResize() in the same task, so the browser only
        // paints the final width. Previously it ran after a timeout, when the narrower autoResize()
        // width was already painted for a moment.
        var fResize = function(oCol) {
          var oWidth = oCol.data('_exfWidth');
          var jqCol = $('#' + oCol.getId());
          var jqLabel = jqCol.find('label');
          var iWidth = null;
          var iColIdx = oTable.indexOfColumn(oCol);
          if (! oWidth || oCol.data('_exfCustomColWidth')) {
            return;
          }
          if (! oCol.getWidth() && oWidth.auto === true && oInitWidths[iColIdx] !== undefined) {
            oCol.setWidth(oInitWidths[iColIdx] + 'px');
          }
          if (oCol.getVisible() === true && oWidth.auto === true) {
            if (! jqLabel[0]) {
              return;
            }
            // The width just set by autoResize() - not yet rendered. autoResize() always sets pixels.
            // Any other unit (e.g. %) would be misread by parseFloat() (3% would become 3px), so use
            // the rendered width then.
            var fColWidth = /^\d+(\.\d+)?px$/.test(oCol.getWidth())
              ? parseFloat(oCol.getWidth())
              : jqCol.outerWidth();
            var iPadding = jqCol.outerWidth() - jqLabel.width();
            var iTextWidth = fnGetTextWidth(jqLabel[0]);
            var sAbbrev = oCol.data('_exfAbbreviation');
            // We compare with 95% width to avoid browser truncation.
            var fLabelWidth = (fColWidth - iPadding) * 0.95;
            // If the caption overflows and isn't abbreviated, use the abbreviation instead. The new
            // caption text must be rendered before it can be measured, so this case still waits for
            // the next rendering.
            if (iTextWidth > fLabelWidth && oCol.getLabel()?.getText() !== sAbbrev) {
              oCol.getLabel()?.setText(sAbbrev);
              // Reiterate the resize function for this column, but with a delay to account for async results.
              // The table may be destroyed meanwhile, e.g. if its dialog was closed.
              setTimeout(function() {
                if (! isDestroyed(oTable)) {
                  fResize(oCol);
                }
              }, 0);
              return;
            }
            if (iTextWidth > fLabelWidth) {
              fColWidth = iTextWidth + iPadding + 1;
              oCol.setWidth(fColWidth.toString() + 'px');
            }
            if (oWidth.min) {
              iWidth = $('<div style="width: ' + oWidth.min + '"></div>').width();
              if (fColWidth < iWidth) {
                oCol.setWidth(oWidth.min);
              }
            }
            if (oWidth.max) {
              iWidth = $('<div style="width: ' + oWidth.max + '"></div>').width();
              if (fColWidth > iWidth) {
                oCol.setWidth(oWidth.max);
              }
            }
          }
        };

        oTable.getColumns().forEach(function(oCol) {
          fResize(oCol);
        });
      }

      // manually resized columns should always keep their width
      // (only skipping them didnt work, so we set the saved value then return)
      // They are already set above; this deferred pass only restores the saved width if something
      // changed it meanwhile. Unchanged values cause no update.
      setTimeout(function() {
        if (isDestroyed(oTable)) {
          return;
        }
        oTable.getColumns().forEach(function(oCol) {
          if (oCol.data('_exfCustomColWidth')) {
            oCol.setWidth(oCol.data('_exfCustomColWidth'));
          }
        });
      }, 0);

    } finally {
      // End the resize phase after the deferred passes above, also if an error was thrown. The error
      // itself is not caught and still reaches the console.
      setTimeout(function() {
        if (isDestroyed(oTable)) {
          return;
        }
        oTable.data(AUTO_RESIZING_KEY, false);  // done auto resizing
        update(oTable);
      }, 0);
    }
  }

  return {
    getState: getState,
    isAutoResizing: isAutoResizing,
    isColumnSizingPending: isColumnSizingPending,
    countDataLoad: countDataLoad,
    prepareColumnSizing: prepareColumnSizing,
    cancelBusy: cancelBusy,
    onRowsUpdated: onRowsUpdated,
    update: update,
    fixRowHeight: fixRowHeight,
    fillAvailableHeight: fillAvailableHeight,
    resizeColumns: resizeColumns
  };

})));
