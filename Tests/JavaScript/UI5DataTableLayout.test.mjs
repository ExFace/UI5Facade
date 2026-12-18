import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {afterEach, test} from 'node:test';

const exfTableLayout = createRequire(import.meta.url)('../../Facades/js/exfTableLayout.js');
const state = oTable => exfTableLayout.getState(oTable);
const oRealTimers = {setTimeout: globalThis.setTimeout, clearTimeout: globalThis.clearTimeout};

// The layout logic uses the globals of the browser. Every case installs its own mocks in
// createTable(), so give the real timers back to the test runner afterwards.
afterEach(() => {
    globalThis.setTimeout = oRealTimers.setTimeout;
    globalThis.clearTimeout = oRealTimers.clearTimeout;
});

function createTable({bVisible = true} = {}) {
    const oData = new Map();
    const aTimers = [];
    const aBusy = [];
    const aListeners = [];
    let iAutoResizes = 0;
    let iTimerId = 0;
    const oColumn = {
        sWidth: '80px',
        getId: () => 'description',
        getVisible: () => true,
        getWidth() { return this.sWidth; },
        setWidth(sWidth) { this.sWidth = sWidth; },
        data: sKey => sKey === '_exfWidth' ? {auto: true} : null,
        getLabel: () => ({getText: () => 'Description'}),
        autoResize() {
            iAutoResizes++;
            this.sWidth = '320px';
            oTable.iCellHeight = 32;
        }
    };
    const oTable = {
        bVisible,
        iWidth: 900,
        iCellHeight: 128,
        iRowHeight: 0,
        iHeaderHeight: null,
        iMinRows: 10,
        aRows: [{}],
        data(sKey, mValue) {
            if (arguments.length === 2) {
                oData.set(sKey, mValue);
            }
            return oData.get(sKey) ?? null;
        },
        getColumns: () => [oColumn],
        indexOfColumn: () => 0,
        getModel() { return {getProperty: () => this.aRows, getData: () => ({rows: this.aRows})}; },
        getRowHeight() { return this.iRowHeight; },
        setRowHeight(iHeight) { this.iRowHeight = iHeight; },
        getColumnHeaderHeight() { return this.iHeaderHeight; },
        setColumnHeaderHeight(iHeight) { this.iHeaderHeight = iHeight; },
        getMinAutoRowCount() { return this.iMinRows; },
        setMinAutoRowCount(iCount) { this.iMinRows = iCount; },
        setBusyIndicatorDelay() { return this; },
        setBusy(bBusy) { aBusy.push(bBusy); return this; },
        getDomRef: sSuffix => sSuffix === 'vsb' ? null : ({
            outerHeight: () => 215,
            height: () => 214,
            css() {}
        }),
        $() {
            return {
                length: 1,
                is: () => this.bVisible,
                innerWidth: () => this.bVisible ? this.iWidth : 0,
                parent: () => ({height: () => 255}),
                outerHeight: () => 255,
                find: sSelector => {
                    if (sSelector === '.sapUiTableHeaderRow') {
                        return {height: () => (this.iHeaderHeight ?? (this.iRowHeight || 32)) + 1};
                    }
                    if (sSelector === '.sapUiTableCCnt .sapUiTableContentRow:not(.sapUiTableRowHidden)') {
                        return {length: this.iRenderedDataRows ?? this.aRows.length};
                    }
                    assert.equal(sSelector, '.sapUiTableContentRow .sapUiTableCellInner > *');
                    return {map: fnMap => ({get: () => [fnMap.call({outerHeight: () => this.iCellHeight})]})};
                }
            };
        }
    };
    const $ = mElement => {
        if (typeof mElement !== 'string') {
            return mElement;
        }
        assert.equal(mElement, '#description');
        const oHeader = oTable.oHeader ?? {};
        const oLabelDom = {
            scrollWidth: oHeader.scrollWidth ?? 100,
            clientWidth: oHeader.labelWidth ?? 100,
            ownerDocument: {createRange: () => ({
                selectNodeContents() {},
                getBoundingClientRect: () => ({width: oHeader.textWidth ?? 20})
            })}
        };
        return {
            length: 1,
            width: () => 320,
            outerWidth: () => oHeader.outerWidth ?? 117,
            find: () => ({0: oLabelDom, width: () => oHeader.labelWidth ?? 100})
        };
    };
    const sap = {ui: {core: {ResizeHandler: {register: (oControl, fnListener) => {
        assert.equal(oControl, oTable);
        aListeners.push(fnListener);
        return 'resize-listener';
    }}}}};
    globalThis.$ = $;
    globalThis.sap = sap;
    globalThis.setTimeout = (fnTimer, iDelay) => {
        aTimers.push({iId: ++iTimerId, fnTimer, iDelay});
        return iTimerId;
    };
    globalThis.clearTimeout = iId => {
        const iIndex = aTimers.findIndex(oTimer => oTimer.iId === iId);
        if (iIndex >= 0) {
            aTimers.splice(iIndex, 1);
        }
    };
    const resize = () => exfTableLayout.resizeColumns(oTable, oTable.getModel());
    const update = () => exfTableLayout.onRowsUpdated(oTable, {bFixedRowHeightHint: false, fnResizeColumns: resize});
    // Runs the deferred tasks (setTimeout 0) of the layout logic. The long timers (busy timeout and
    // fallback column resize) stay in aTimers and are only run explicitly by the cases.
    const flush = () => {
        let iCallbacks = 0;
        for (let iIndex = aTimers.findIndex(oTimer => ! oTimer.iDelay); iIndex >= 0;
            iIndex = aTimers.findIndex(oTimer => ! oTimer.iDelay)) {
            assert.ok(++iCallbacks < 100, 'Deferred column sizing must settle.');
            aTimers.splice(iIndex, 1)[0].fnTimer();
        }
    };
    const findTimer = iDelay => aTimers.find(oTimer => oTimer.iDelay === iDelay);
    return {oTable, oColumn, aListeners, aTimers, aBusy, resize, update, flush, findTimer, autoResizes: () => iAutoResizes};
}

test('a resize skipped in a hidden tab is retried when the table becomes visible', () => {
    const {oTable, oColumn, aListeners, resize, update, flush, autoResizes} = createTable({bVisible: false});
    resize();
    update();
    assert.equal(state(oTable).bColumnsResizePending, true);
    assert.equal(autoResizes(), 0);
    oTable.bVisible = true;
    aListeners[0]();
    assert.equal(oTable.getRowHeight(), 0, 'Height measurement must wait for column sizing.');
    flush();
    assert.equal(autoResizes(), 1);
    assert.equal(oColumn.getWidth(), '320px');
    assert.equal(oTable.getRowHeight(), 32);
    assert.equal(state(oTable).bColumnsResizePending, false);
    update();
    assert.equal(aListeners.length, 1, 'Rerendering must not register additional resize listeners.');
    assert.equal(autoResizes(), 1);
});

test('wider columns invalidate a tall measurement without requiring another search', () => {
    const {oTable, oColumn, update} = createTable();
    const aRowsOriginal = oTable.aRows;
    update();
    assert.equal(oTable.getRowHeight(), 128);
    oColumn.sWidth = '320px';
    oTable.iCellHeight = 32;
    update();
    assert.equal(oTable.aRows, aRowsOriginal);
    assert.equal(oTable.getRowHeight(), 32);
    assert.equal(oTable.getMinAutoRowCount(), 6);
});

test('container width changes invalidate the height of columns with unchanged relative widths', () => {
    const {oTable, oColumn, aListeners, update} = createTable();
    oColumn.sWidth = '50%';
    update();
    oTable.iWidth = 1400;
    oTable.iCellHeight = 32;
    aListeners[0]();
    assert.equal(oTable.getRowHeight(), 32);
});

test('virtualization and height-only resize events retain the maximum for the same width layout', () => {
    const {oTable, aListeners, update} = createTable();
    update();
    oTable.iCellHeight = 16;
    aListeners[0]();
    update();
    assert.equal(oTable.getRowHeight(), 128);
    assert.equal(oTable.getMinAutoRowCount(), 1);
});

test('row updates during automatic sizing do not cache unfinished column measurements', () => {
    const {oTable, update, resize, flush, autoResizes} = createTable();
    update();
    assert.equal(oTable.getRowHeight(), 128);
    resize();
    update();
    assert.equal(oTable.getRowHeight(), 128);
    flush();
    assert.equal(oTable.getRowHeight(), 32);
    assert.equal(autoResizes(), 1);
});

test('a search restores the original row sample before column sizing instead of sampling one short row', () => {
    const {oTable, oColumn, update, resize, flush} = createTable();
    update();
    assert.equal(oTable.getMinAutoRowCount(), 1);
    const aSamples = [];
    oColumn.autoResize = () => {
        aSamples.push({minimum: oTable.getMinAutoRowCount(), height: oTable.getRowHeight()});
        oColumn.setWidth('320px');
        oTable.iCellHeight = 32;
    };
    oTable.aRows = [{}];
    exfTableLayout.prepareColumnSizing(oTable, resize);
    update();
    flush();
    assert.deepEqual(aSamples, [{minimum: 10, height: 0}]);
    assert.equal(oTable.getRowHeight(), 32);
    assert.equal(oTable.getMinAutoRowCount(), 6);
});

test('empty data does not leave automatic sizing active', () => {
    const {oTable, update, resize, autoResizes} = createTable();
    oTable.aRows = [];
    state(oTable).bColumnsResizePending = true;
    resize();
    update();
    assert.equal(autoResizes(), 0);
    assert.notEqual(oTable.data('_exfIsAutoResizing'), true);
    assert.equal(state(oTable).bColumnsResizePending, false);
});

test('a search does not collapse rows if no visible column has an automatic width', () => {
    const {oTable, oColumn, aBusy, update, resize} = createTable();
    update();
    oColumn.data = sKey => sKey === '_exfWidth' ? {auto: false} : null;
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.equal(oTable.getRowHeight(), 128);
    assert.equal(oTable.getMinAutoRowCount(), 1);
    assert.equal(state(oTable).fnEndBusy, null);
    assert.deepEqual(aBusy, []);
});

test('a search does not collapse rows without data or before any height correction', () => {
    const {oTable, aBusy, update, resize} = createTable();
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.equal(state(oTable).fnEndBusy, null, 'No previous correction, nothing to reset.');
    // Skip the column sizing requested above to get to the row-height correction
    state(oTable).bColumnsResizePending = false;
    update();
    oTable.aRows = [];
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.equal(oTable.getRowHeight(), 128);
    assert.equal(state(oTable).fnEndBusy, null);
    assert.deepEqual(aBusy, []);
});

test('collapsed rows stay busy until the corrected row height is stable', () => {
    const {oTable, aTimers, aBusy, update, resize, flush} = createTable();
    update();
    oTable.aRows = [{}];
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.deepEqual(aBusy, [true]);
    const iBusyTimer = state(oTable).iBusyTimer;
    assert.ok(aTimers.some(oTimer => oTimer.iId === iBusyTimer), 'The safety timeout must be armed.');
    update();
    flush();
    assert.equal(oTable.getRowHeight(), 32);
    assert.deepEqual(aBusy, [true], 'The correction changed the height, so the layout is not final yet.');
    update();
    assert.deepEqual(aBusy, [true, false]);
    assert.ok(! aTimers.some(oTimer => oTimer.iId === iBusyTimer), 'The safety timeout must be cleared.');
    update();
    assert.deepEqual(aBusy, [true, false], 'Later row updates must not touch the busy state.');
});

test('a new data request keeps its busy indicator after the layout settles', () => {
    const {oTable, aTimers, aBusy, update, resize, flush} = createTable();
    update();
    oTable.aRows = [{}];
    exfTableLayout.prepareColumnSizing(oTable, resize);
    const iBusyTimer = state(oTable).iBusyTimer;
    exfTableLayout.cancelBusy(oTable);
    assert.ok(! aTimers.some(oTimer => oTimer.iId === iBusyTimer));
    update();
    flush();
    update();
    assert.deepEqual(aBusy, [true]);
});

test('hidden tables do not show the busy indicator for the collapse', () => {
    const {oTable, aBusy, update, resize} = createTable();
    update();
    oTable.bVisible = false;
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.deepEqual(aBusy, []);
    assert.equal(state(oTable).fnEndBusy, null);
});

test('columns are not measured while the DOM still shows the empty table after a load', () => {
    const {oTable, resize, update, flush, autoResizes} = createTable();
    oTable.iRenderedDataRows = 0;
    state(oTable).bColumnsResizePending = true;
    resize();
    assert.equal(autoResizes(), 0, 'Measuring now would only consider the column headers.');
    assert.equal(state(oTable).bColumnsResizePending, true);
    oTable.iRenderedDataRows = 1;
    update();
    flush();
    assert.equal(autoResizes(), 1);
    assert.equal(state(oTable).bColumnsResizePending, false);
});

test('a fallback resize before rendering finished is checked again by the next layout update', () => {
    const {oTable, resize, update, flush, findTimer, autoResizes} = createTable();
    exfTableLayout.prepareColumnSizing(oTable, resize);
    const oFallback = findTimer(1000);
    assert.ok(oFallback, 'The timer is only a late safety net.');
    oFallback.fnTimer();
    assert.equal(autoResizes(), 1);
    assert.equal(state(oTable).bColumnsResizeVerify, true);
    update();
    flush();
    assert.equal(autoResizes(), 2, 'The update following the resize measures the rendered data once more.');
    assert.equal(state(oTable).bColumnsResizeVerify, false);
    update();
    flush();
    assert.equal(autoResizes(), 2, 'Later row updates must not resize again.');
});

test('the fallback timer does nothing if the layout update already resized the columns', () => {
    const {oTable, update, flush, findTimer, autoResizes} = createTable();
    exfTableLayout.prepareColumnSizing(oTable, () => { throw new Error('Must not resize again.'); });
    update();
    flush();
    assert.equal(autoResizes(), 1);
    findTimer(1000).fnTimer();
    assert.notEqual(state(oTable).bColumnsResizeVerify, true);
});

function setColumnData(oColumn, oValues) {
    oColumn.data = sKey => oValues[sKey] ?? null;
}

test('a truncated caption widens the column in the same task as autoResize', () => {
    const {oTable, oColumn, resize} = createTable();
    const aWidths = [];
    setColumnData(oColumn, {_exfWidth: {auto: true}, _exfAbbreviation: 'Description'});
    oColumn.setWidth = sWidth => { aWidths.push(sWidth); oColumn.sWidth = sWidth; };
    oColumn.autoResize = () => oColumn.setWidth('88px');
    // The DOM still shows the previous, wider column: the caption fits there, so
    // scrollWidth equals the label box and only the Range reports the text width.
    oTable.oHeader = {textWidth: 99, scrollWidth: 229, labelWidth: 229, outerWidth: 246};
    resize();
    assert.deepEqual(aWidths, ['88px', '117px'], 'Only the final width must remain after this task.');
});

test('a caption that fits keeps the measured content width', () => {
    const {oTable, oColumn, resize} = createTable();
    setColumnData(oColumn, {_exfWidth: {auto: true}, _exfAbbreviation: 'Description'});
    oColumn.autoResize = () => oColumn.setWidth('246px');
    oTable.oHeader = {textWidth: 26, scrollWidth: 100, labelWidth: 100, outerWidth: 117};
    resize();
    assert.equal(oColumn.getWidth(), '246px');
});

test('manually resized columns keep their width without being auto-resized first', () => {
    const {oColumn, resize, flush, autoResizes} = createTable();
    setColumnData(oColumn, {_exfWidth: {auto: true}, _exfCustomColWidth: '150px'});
    resize();
    assert.equal(autoResizes(), 0);
    assert.equal(oColumn.getWidth(), '150px');
    flush();
    assert.equal(oColumn.getWidth(), '150px');
});

test('UI5 versions without Column.autoResize() fall back to Table.autoResizeColumn()', () => {
    const {oTable, oColumn, resize, flush} = createTable();
    const aIndices = [];
    delete oColumn.autoResize;
    oTable.autoResizeColumn = iIndex => {
        aIndices.push(iIndex);
        oColumn.setWidth('320px');
    };
    resize();
    flush();
    assert.deepEqual(aIndices, [0]);
    assert.equal(oColumn.getWidth(), '320px');
    assert.equal(oTable.data('_exfIsAutoResizing'), false);
});

test('without any auto-resize API the columns keep their width and the resize phase ends', () => {
    const {oTable, oColumn, resize, flush} = createTable();
    delete oColumn.autoResize;
    resize();
    flush();
    assert.equal(oColumn.getWidth(), '80px');
    assert.equal(oTable.data('_exfIsAutoResizing'), false);
});

test('an error during the resize does not block later layout updates', () => {
    const {oTable, oColumn, resize, update, flush} = createTable();
    oColumn.autoResize = () => { throw new Error('UI5 failure'); };
    assert.throws(() => resize(), /UI5 failure/, 'The error must still be reported.');
    flush();
    assert.equal(oTable.data('_exfIsAutoResizing'), false);
    update();
    assert.equal(oTable.getRowHeight(), 128, 'The row-height correction must still run.');
});

test('the autoResizeColumn() fallback uses the index among visible columns', () => {
    const {oTable, oColumn, resize, flush} = createTable();
    const oHidden = {getId: () => 'description', getVisible: () => false, data: () => null};
    const aIndices = [];
    oTable.getColumns = () => [oHidden, oColumn];
    oTable.indexOfColumn = oCol => oTable.getColumns().indexOf(oCol);
    delete oColumn.autoResize;
    oTable.autoResizeColumn = iIndex => aIndices.push(iIndex);
    resize();
    flush();
    assert.deepEqual(aIndices, [0], 'A hidden column in front must not shift the index.');
});

test('a width without pixels is not misread as pixels when the caption is checked', () => {
    const {oTable, oColumn, resize} = createTable();
    setColumnData(oColumn, {_exfWidth: {auto: true}, _exfAbbreviation: 'Description'});
    oColumn.autoResize = () => oColumn.setWidth('50%');
    // parseFloat('50%') would give 50: the caption (40) would then look truncated in a column of
    // 50 - 17 = 33 pixels and the column would be set to 58px. The rendered width of 117px is used.
    oTable.oHeader = {textWidth: 40, scrollWidth: 100, labelWidth: 100, outerWidth: 117};
    resize();
    assert.equal(oColumn.getWidth(), '50%');
});

test('timers of a destroyed table do not touch it anymore', () => {
    const {oTable, aTimers, aBusy, update, resize} = createTable();
    update();
    oTable.aRows = [{}];
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.deepEqual(aBusy, [true]);
    oTable.bIsDestroyed = true;
    oTable.setBusy = () => { throw new Error('A destroyed table must not be set busy.'); };
    oTable.data = () => { throw new Error('A destroyed table must not be accessed.'); };
    // Busy timeout and fallback column resize
    assert.doesNotThrow(() => {
        while (aTimers.length > 0) {
            aTimers.shift().fnTimer();
        }
    });
    assert.doesNotThrow(() => exfTableLayout.cancelBusy(oTable));
    assert.doesNotThrow(() => exfTableLayout.update(oTable));
});

test('the deferred end of a column resize ignores a table destroyed meanwhile', () => {
    const {oTable, resize, flush} = createTable();
    resize();
    oTable.bIsDestroyed = true;
    oTable.data = () => { throw new Error('A destroyed table must not be accessed.'); };
    assert.doesNotThrow(() => flush());
});

test('the retry after switching to the abbreviated caption ignores a table destroyed meanwhile', () => {
    const {oTable, oColumn, resize, flush} = createTable();
    const aTexts = [];
    setColumnData(oColumn, {_exfWidth: {auto: true}, _exfAbbreviation: 'Desc'});
    oColumn.getLabel = () => ({getText: () => 'Description', setText: sText => aTexts.push(sText)});
    oColumn.autoResize = () => oColumn.setWidth('88px');
    oTable.oHeader = {textWidth: 99, scrollWidth: 229, labelWidth: 229, outerWidth: 246};
    resize();
    assert.deepEqual(aTexts, ['Desc'], 'The abbreviation is used, the retry waits for the next rendering.');
    oTable.bIsDestroyed = true;
    oTable.indexOfColumn = () => { throw new Error('A destroyed table must not be accessed.'); };
    oTable.data = () => { throw new Error('A destroyed table must not be accessed.'); };
    assert.doesNotThrow(() => flush());
});

test('other code asks the layout logic instead of reading its state', () => {
    const {oTable, resize} = createTable();
    assert.equal(exfTableLayout.isAutoResizing(oTable), false);
    assert.equal(exfTableLayout.isColumnSizingPending(oTable), false);
    oTable.data('_exfIsAutoResizing', true);
    assert.equal(exfTableLayout.isAutoResizing(oTable), true);
    oTable.data('_exfIsAutoResizing', false);
    exfTableLayout.prepareColumnSizing(oTable, resize);
    assert.equal(exfTableLayout.isColumnSizingPending(oTable), true);
});

test('tables that must keep their row height (e.g. next to a Gantt chart) only get column widths', () => {
    const {oTable, oColumn, aListeners, resize, flush, autoResizes} = createTable();
    const update = () => exfTableLayout.onRowsUpdated(oTable, {
        bAdjustRowHeight: false,
        bFixedRowHeightHint: false,
        fnResizeColumns: resize
    });
    exfTableLayout.prepareColumnSizing(oTable, resize);
    update();
    flush();
    assert.equal(autoResizes(), 1, 'Column widths are still optimized.');
    assert.equal(oColumn.getWidth(), '320px');
    aListeners[0]();
    update();
    assert.equal(oTable.getRowHeight(), 0, 'The row height must stay the one given by UI5.');
    assert.equal(oTable.getMinAutoRowCount(), 10);
    assert.equal(state(oTable).iMinRowsOriginal, null);
    assert.equal(state(oTable).bColumnsResizeVerify, false);
});
