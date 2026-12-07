import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {test} from 'node:test';

const sSource = readFileSync(new URL('../../Facades/Elements/UI5DataTable.php', import.meta.url), 'utf8');
const exfTableLayout = createRequire(import.meta.url)('../../Facades/js/exfTableLayout.js');

function createViewport({iRowAllocation = 483, iScrollbarHeight = iRowAllocation, bScrollbar = true} = {}) {
    const oRowContainer = {style: {height: iRowAllocation + 'px', minHeight: ''}};
    const oScrollbar = {
        style: {maxHeight: iScrollbarHeight + 'px', minHeight: ''},
        firstElementChild: {style: {height: '4830px', paddingBottom: ''}}
    };
    const jqRowContainer = {
        height: () => Math.max(
            parseFloat(oRowContainer.style.height),
            parseFloat(oRowContainer.style.minHeight) || 0
        ),
        outerHeight() { return this.height() + 1; },
        css(sName, sValue) {
            assert.equal(sName, 'min-height');
            oRowContainer.style.minHeight = sValue;
        }
    };
    const oTable = {
        getDomRef(sSuffix) {
            assert.equal(sSuffix, 'vsb');
            return bScrollbar ? oScrollbar : null;
        }
    };
    return {
        oRowContainer,
        oScrollbar,
        jqRowContainer,
        run: iAvailable => exfTableLayout.fillAvailableHeight(oTable, oRowContainer, jqRowContainer, iAvailable),
        scrollRange: () => parseFloat(oScrollbar.firstElementChild.style.height)
            + (parseFloat(oScrollbar.firstElementChild.style.paddingBottom) || 0)
            - Math.max(
                parseFloat(oScrollbar.style.maxHeight),
                parseFloat(oScrollbar.style.minHeight) || 0
            )
    };
}

test('unused height stays inside the table without stretching complete rows', () => {
    const {oRowContainer, oScrollbar, jqRowContainer, run, scrollRange} = createViewport();
    const iOriginalRange = scrollRange();
    run(604);
    assert.equal(jqRowContainer.outerHeight(), 604, 'Fill exactly to the available boundary, including the border.');
    assert.equal(oRowContainer.style.height, '483px', 'Keep UI5 row allocation unchanged.');
    assert.equal(oScrollbar.style.minHeight, '603px');
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '120px');
    assert.equal(scrollRange(), iOriginalRange, 'The same native range must still reach the last data row.');
    run(604);
    assert.equal(jqRowContainer.outerHeight(), 604);
    assert.equal(scrollRange(), iOriginalRange, 'Repeated row updates must not accumulate padding.');
});

test('resizing columns recalculates empty space after UI5 changes the complete row allocation', () => {
    const {oRowContainer, oScrollbar, jqRowContainer, run, scrollRange} = createViewport();
    run(604);
    oRowContainer.style.height = '562px';
    oScrollbar.style.maxHeight = '562px';
    const iExpectedRange = 4830 - 562;
    run(604);
    assert.equal(jqRowContainer.outerHeight(), 604);
    assert.equal(oRowContainer.style.height, '562px');
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '41px');
    assert.equal(scrollRange(), iExpectedRange);
});

test('the filler shrinks again and never reduces the space required for a complete row', () => {
    const {oRowContainer, oScrollbar, jqRowContainer, run, scrollRange} = createViewport();
    const iOriginalRange = scrollRange();
    run(604);
    run(500);
    assert.equal(jqRowContainer.outerHeight(), 500);
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '16px');
    run(300);
    assert.equal(oRowContainer.style.minHeight, '299px');
    assert.equal(jqRowContainer.outerHeight(), 484, 'Do not clip an allocation while UI5 is updating its row count.');
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '0px');
    assert.equal(scrollRange(), iOriginalRange);
});

test('fixed rows retain their reserved scrollbar area while only the empty tail is added', () => {
    const {oScrollbar, run, scrollRange} = createViewport({iScrollbarHeight: 161});
    const iOriginalRange = scrollRange();
    run(604);
    assert.equal(oScrollbar.style.minHeight, '281px');
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '120px');
    assert.equal(scrollRange(), iOriginalRange);
});

test('the table area also fills its container when no scrollbar DOM is available', () => {
    const {jqRowContainer, run} = createViewport({bScrollbar: false});
    run(604);
    assert.equal(jqRowContainer.outerHeight(), 604);
});

test('missing UI5 inline sizes remove the scrollbar extension instead of writing NaN', () => {
    const {oRowContainer, oScrollbar, run} = createViewport();
    run(604);
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '120px');
    oRowContainer.style.height = '';
    run(604);
    assert.equal(oScrollbar.style.minHeight, '');
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '');
    oRowContainer.style.height = '483px';
    oScrollbar.style.maxHeight = '';
    run(604);
    assert.equal(oScrollbar.style.minHeight, '');
    assert.equal(oScrollbar.firstElementChild.style.paddingBottom, '');
});

test('a parent resize updates the filler even when the complete row allocation is unchanged', () => {
    const sResize = sSource.match(/\$this->addOnResizeScript\("([^"]*)"\);/)[1]
        .replaceAll('{$this->getId()}', 'table');
    const sAbstract = readFileSync(new URL('../../Facades/Elements/UI5AbstractElement.php', import.meta.url), 'utf8');
    const sHooks = sAbstract.match(/protected function registerResizeListeners\b[\s\S]*?<<<JS\r?\n([\s\S]*?)^JS\);/m)[1]
        .replaceAll('{$this->getOnResizeScript()}', sResize)
        .replaceAll('{$this->getId()}', 'table');
    const {oRowContainer, jqRowContainer, run, scrollRange} = createViewport();
    const iOriginalRange = scrollRange();
    let iAvailableHeight = 604;
    const oParent = {};
    const aListeners = [];
    const oTable = {getParent: () => oParent};
    // The hook must hand the table to the layout logic. The logic itself is covered by the other cases.
    const exfTableLayoutStub = {
        update(oUpdatedTable) {
            assert.equal(oUpdatedTable, oTable);
            run(iAvailableHeight);
        }
    };
    const sap = {
        f: {DynamicPage: class {}},
        m: {IconTabFilter: class {}},
        ui: {
            getCore: () => ({byId: () => oTable}),
            core: {ResizeHandler: {register(oControl, fnListener) {
                assert.equal(oControl, oParent);
                aListeners.push(fnListener);
            }}}
        }
    };
    new Function('sap', 'oController', 'setTimeout', 'exfTableLayout', sHooks)(
        sap, {findParentOfType: () => null}, fnTimer => fnTimer(), exfTableLayoutStub
    );
    assert.equal(aListeners.length, 1);
    run(iAvailableHeight);
    assert.equal(jqRowContainer.outerHeight(), 604);
    iAvailableHeight = 614;
    aListeners[0]();
    assert.equal(jqRowContainer.outerHeight(), 614);
    assert.equal(oRowContainer.style.height, '483px');
    assert.equal(scrollRange(), iOriginalRange);
});
