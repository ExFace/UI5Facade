import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {test} from 'node:test';

const exfTableLayout = createRequire(import.meta.url)('../../Facades/js/exfTableLayout.js');
// jQuery is replaced by an identity function: the table mock hands out the cell mocks directly
globalThis.$ = oElement => oElement;

function createTable({bFixedHint = true, bWrapping = true, bColumnVisible = true} = {}) {
    const oData = new Map();
    const oColumn = {
        bVisible: bColumnVisible,
        getVisible() { return this.bVisible; },
        getTemplate: () => ({getWrapping: () => bWrapping})
    };
    const oTable = {
        iMinRows: 5,
        iRowHeight: 0,
        iHeaderHeight: null,
        iCellHeight: 160,
        aRows: Array.from({length: 30}, () => ({})),
        data(sKey, mValue) {
            if (arguments.length === 2) {
                oData.set(sKey, mValue);
            }
            return oData.get(sKey) ?? null;
        },
        getColumns: () => [oColumn],
        getModel() { return {getProperty: () => this.aRows}; },
        getMinAutoRowCount() { return this.iMinRows; },
        setMinAutoRowCount(iValue) { this.iMinRows = iValue; },
        getRowHeight() { return this.iRowHeight; },
        setRowHeight(iValue) { this.iRowHeight = iValue; },
        getColumnHeaderHeight() { return this.iHeaderHeight; },
        setColumnHeaderHeight(iValue) { this.iHeaderHeight = iValue; },
        getDomRef(sSuffix) {
            if (sSuffix === 'vsb') {
                return null;
            }
            assert.equal(sSuffix, 'tableCCnt');
            return {outerHeight: () => 529, height: () => 528, css() {}};
        },
        $() {
            return {
                is: () => true,
                parent: () => ({height: () => 654}),
                outerHeight: () => 0,
                prop(sName) {
                    assert.equal(sName, 'scrollHeight');
                    return 623;
                },
                find: sSelector => {
                    if (sSelector === '.sapUiTableHeaderRow') {
                        return {height: () => 33};
                    }
                    assert.equal(sSelector, '.sapUiTableContentRow .sapUiTableCellInner > *');
                    return {map: fnMap => ({get: () => [fnMap.call({outerHeight: () => this.iCellHeight})]})};
                }
            };
        }
    };
    return {oTable, oColumn, run: () => exfTableLayout.fixRowHeight(oTable, bFixedHint)};
}

test('runtime wrapping overrides a fixed-height hint and fits the zero-height Auto root', () => {
    const {oTable, run} = createTable();
    run();
    assert.equal(oTable.getRowHeight(), 160);
    assert.equal(oTable.getMinAutoRowCount(), 3);
    assert.ok(oTable.getMinAutoRowCount() * (oTable.getRowHeight() + 1) <= 654 - (623 - 529));
    assert.ok(oTable.getMinAutoRowCount() < oTable.aRows.length);
    run();
    assert.equal(oTable.getRowHeight(), 160);
    assert.equal(oTable.getMinAutoRowCount(), 3);
});

test('fixed-height non-wrapping tables keep their original UI5 properties', () => {
    const {oTable, run} = createTable({bWrapping: false});
    run();
    assert.equal(oTable.getRowHeight(), 0);
    assert.equal(oTable.getMinAutoRowCount(), 5);
    assert.equal(oTable.getColumnHeaderHeight(), null);
    assert.equal(exfTableLayout.getState(oTable).iMinRowsOriginal, null);
});

test('enabling an initially hidden wrapping column activates height correction', () => {
    const {oTable, oColumn, run} = createTable({bColumnVisible: false});
    run();
    assert.equal(oTable.getRowHeight(), 0);
    oColumn.bVisible = true;
    run();
    assert.equal(oTable.getRowHeight(), 160);
    assert.equal(oTable.getMinAutoRowCount(), 3);
});

test('new shorter data restores the configured minimum after a tall runtime wrapping row', () => {
    const {oTable, run} = createTable();
    run();
    oTable.aRows = [{}];
    oTable.iCellHeight = 48;
    run();
    assert.equal(oTable.getRowHeight(), 48);
    assert.equal(oTable.getMinAutoRowCount(), 5);
});

test('hiding the wrapping column allows an already adjusted table to shrink again', () => {
    const {oTable, oColumn, run} = createTable();
    run();
    oColumn.bVisible = false;
    oTable.iCellHeight = 32;
    exfTableLayout.getState(oTable).aRowsMeasured = null;
    run();
    assert.equal(oTable.getRowHeight(), 32);
    assert.equal(oTable.getMinAutoRowCount(), 5);
});

test('variable-height HTML recognized by PHP still gets measured without a wrapping property', () => {
    const {oTable, oColumn, run} = createTable({bFixedHint: false});
    oColumn.getTemplate = () => ({});
    run();
    assert.equal(oTable.getRowHeight(), 160);
    assert.equal(oTable.getMinAutoRowCount(), 3);
});

test('a reload into the same rows array allows the row height to shrink', () => {
    const {oTable, run} = createTable();
    run();
    assert.equal(oTable.getRowHeight(), 160);
    oTable.iCellHeight = 48;
    run();
    assert.equal(oTable.getRowHeight(), 160, 'Keep the height while the same data is virtualized.');
    exfTableLayout.countDataLoad(oTable);
    run();
    assert.equal(oTable.getRowHeight(), 48);
    assert.equal(oTable.getMinAutoRowCount(), 5);
});

test('rows added or removed in place start a fresh measurement', () => {
    const {oTable, run} = createTable();
    run();
    oTable.iCellHeight = 48;
    oTable.aRows.pop();
    run();
    assert.equal(oTable.getRowHeight(), 48);
    assert.equal(oTable.getMinAutoRowCount(), 5);
});
