import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {test} from 'node:test';

const exfTableLayout = createRequire(import.meta.url)('../../Facades/js/exfTableLayout.js');
// jQuery is replaced by an identity function: the table mock hands out the cell mocks directly
globalThis.$ = oElement => oElement;

function createTable({iParentHeight = 255, iCellHeight = 128, bVisible = true} = {}) {
    const oData = new Map();
    const aChanges = [];
    const oTable = {
        iMinRows: 10,
        iRowHeight: 0,
        iHeaderHeight: null,
        iCellHeight,
        aRows: [],
        bVisible,
        data(sKey, mValue) {
            if (arguments.length === 2) {
                oData.set(sKey, mValue);
            }
            return oData.get(sKey) ?? null;
        },
        getMinAutoRowCount() { return this.iMinRows; },
        getRowHeight() { return this.iRowHeight; },
        getColumnHeaderHeight() { return this.iHeaderHeight; },
        getModel() { return {getProperty: () => this.aRows}; },
        setMinAutoRowCount(iValue) { aChanges.push('minimum'); this.iMinRows = iValue; },
        setRowHeight(iValue) { aChanges.push('height'); this.iRowHeight = iValue; },
        setColumnHeaderHeight(iValue) { aChanges.push('header'); this.iHeaderHeight = iValue; },
        getDomRef(sSuffix) {
            if (sSuffix === 'vsb') {
                return null;
            }
            assert.equal(sSuffix, 'tableCCnt');
            return {
                outerHeight: () => this.iMinRows * ((this.iRowHeight || 32) + 1),
                height: () => this.iMinRows * ((this.iRowHeight || 32) + 1) - 1,
                css() {}
            };
        },
        $() {
            return {
                is: () => this.bVisible,
                parent: () => ({height: () => iParentHeight}),
                outerHeight: () => this.getDomRef('tableCCnt').outerHeight() + 40,
                find: (sSelector) => {
                    if (sSelector === '.sapUiTableHeaderRow') {
                        return {height: () => (this.iHeaderHeight ?? (this.iRowHeight || 32)) + 1};
                    }
                    assert.equal(sSelector, '.sapUiTableContentRow .sapUiTableCellInner > *');
                    return {map: (fnMap) => ({get: () => [fnMap.call({outerHeight: () => this.iCellHeight})]})};
                }
            };
        }
    };
    return {oTable, aChanges, run: () => exfTableLayout.fixRowHeight(oTable, false)};
}

test('wrapped rows fit the available height even when the configured minimum would overflow', () => {
    const {oTable, aChanges, run} = createTable();
    run();
    assert.equal(oTable.getRowHeight(), 128);
    assert.equal(oTable.getColumnHeaderHeight(), 32);
    assert.equal(oTable.getMinAutoRowCount(), 1);
    assert.ok(oTable.getMinAutoRowCount() * (oTable.getRowHeight() + 1) <= 215);
    const iChanges = aChanges.length;
    run();
    assert.equal(aChanges.length, iChanges, 'A rowsUpdated event caused by the fix must not change properties again.');
});

test('shorter content restores row capacity without losing the original minimum across rerenders', () => {
    const {oTable, run} = createTable();
    run();
    oTable.iCellHeight = 16;
    oTable.aRows = [];
    run();
    assert.equal(oTable.getRowHeight(), 32);
    assert.equal(oTable.getMinAutoRowCount(), 6);
    run();
    assert.equal(oTable.getMinAutoRowCount(), 6);
    oTable.iCellHeight = 128;
    oTable.aRows = [];
    run();
    assert.equal(oTable.getMinAutoRowCount(), 1);
});

test('virtualizing a tall row out of view does not alternate between growing and shrinking rows', () => {
    const {oTable, aChanges, run} = createTable();
    run();
    const iChanges = aChanges.length;
    oTable.iCellHeight = 16;
    run();
    assert.equal(oTable.getRowHeight(), 128);
    assert.equal(oTable.getMinAutoRowCount(), 1);
    assert.equal(aChanges.length, iChanges);
});

test('fractional cell heights round up while the row count rounds down including borders', () => {
    const {oTable, run} = createTable({iParentHeight: 300, iCellHeight: 80.25});
    run();
    assert.equal(oTable.getRowHeight(), 81);
    assert.equal(oTable.getMinAutoRowCount(), 3);
    assert.ok(oTable.getMinAutoRowCount() * (oTable.getRowHeight() + 1) <= 260);
});

test('hidden tables defer measurement until visible and oversized rows retain a valid minimum', () => {
    const {oTable, aChanges, run} = createTable({bVisible: false, iCellHeight: 500});
    run();
    assert.equal(aChanges.length, 0);
    assert.equal(exfTableLayout.getState(oTable).iMinRowsOriginal, null);
    oTable.bVisible = true;
    run();
    assert.equal(oTable.getMinAutoRowCount(), 1);
    assert.equal(oTable.getRowHeight(), 500);
});
