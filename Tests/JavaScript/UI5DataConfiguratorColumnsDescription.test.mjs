import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import {runInNewContext} from 'node:vm';

const source = readFileSync(new URL('../../Facades/js/openui5.controls.js', import.meta.url), 'utf8');

/**
 * Evaluates the custom controls with a minimal `sap` stub and returns the definitions of all extended
 * classes together with all warnings logged while loading or using them.
 */
function loadPanel(fnBaseCreateTable) {
    const classes = {};
    const warnings = [];
    const extend = (name, definition) => {
        classes[name] = definition;
    };
    class Control {
        constructor(settings) {
            Object.assign(this, settings);
        }
    }
    const sap = {
        m: {
            P13nPanel: {extend},
            P13nColumnsPanel: {
                extend,
                getMetadata: () => ({getRenderer: () => ({})}),
                prototype: {_createTable: fnBaseCreateTable}
            },
            Column: Control,
            Text: class Text extends Control {
                setText(text) {
                    this.text = text;
                }
            }
        },
        ui: {core: {VerticalAlign: {Middle: 'Middle'}}}
    };
    runInNewContext(source, {sap, console: {warn: (msg) => warnings.push(msg)}});
    return {definition: classes['exface.openui5.P13nColumnsPanelWithDescription'], classes, warnings};
}

/**
 * Mimics the internal `sap.m.Table` of the panel with one column and a bound row template.
 */
function createInternalTable() {
    const columns = [{setWidth(width) { this.width = width; }}];
    const cells = [];
    return {
        columns,
        cells,
        getColumns: () => columns,
        addColumn: (column) => columns.push(column),
        getBindingInfo: (name) => name === 'items' ? {template: {addCell: (cell) => cells.push(cell)}} : undefined
    };
}

/**
 * Mimics the panel instance with the title setter, which UI5 calls after init().
 */
function createPanel(definition) {
    const panel = {
        title: 'Default',
        getDescriptionColumnTitle() { return this.title; },
        setProperty(name, value) { this.title = value; }
    };
    panel.setDescriptionColumnTitle = definition.setDescriptionColumnTitle;
    return panel;
}

test('adds a description column showing the tooltip of each item', () => {
    const table = createInternalTable();
    const {definition, warnings} = loadPanel(function () {
        this._oTable = table;
    });

    definition._createTable.call(createPanel(definition));

    assert.equal(table.columns.length, 2);
    assert.equal(table.cells[0].text, '{tooltip}');
    assert.deepEqual(warnings, []);
});

test('updates the header when the title is set after the table was created', () => {
    const table = createInternalTable();
    const {definition} = loadPanel(function () {
        this._oTable = table;
    });
    const panel = createPanel(definition);
    definition._createTable.call(panel);
    assert.equal(table.columns[1].header.text, 'Default');

    // UI5 applies the settings of the constructor after init() - i.e. after the table was created
    panel.setDescriptionColumnTitle('Beschreibung');

    assert.equal(table.columns[1].header.text, 'Beschreibung');
});

test('keeps the standard panel and warns if the internal table is missing', () => {
    const {definition, warnings} = loadPanel(function () {});

    assert.doesNotThrow(() => definition._createTable.call(createPanel(definition)));
    assert.equal(warnings.length, 1);
});

test('advanced search options show their hint and fall back to the caption like the sorting tab', () => {
    const {classes} = loadPanel(function () {});
    const searchPanel = classes['exface.openui5.P13AdvancedSearchPanel'];

    assert.equal(searchPanel._buildItemTooltip('The current editor', 'Created by'), 'The current editor');
    assert.equal(searchPanel._buildItemTooltip(null, 'Created by'), 'Created by');
    assert.equal(searchPanel._buildItemTooltip('', 'Created by'), 'Created by');
});

test('advanced search shows the tooltip of the selected field in the closed selector', () => {
    const {classes} = loadPanel(function () {});
    const searchPanel = classes['exface.openui5.P13AdvancedSearchPanel'];
    const searchables = [
        {attribute_alias: 'CREATOR', caption: 'Created by', hint: 'The current editor'},
        {attribute_alias: 'NUMBER', caption: 'Number', hint: null}
    ];

    assert.equal(searchPanel._buildFieldTooltip('CREATOR', searchables), 'The current editor');
    assert.equal(searchPanel._buildFieldTooltip('NUMBER', searchables), 'Number');
    // No selection (e.g. a new row) or a field, that is not offered any more
    assert.equal(searchPanel._buildFieldTooltip('', searchables), null);
    assert.equal(searchPanel._buildFieldTooltip('UNKNOWN', searchables), null);
    assert.equal(searchPanel._buildFieldTooltip('CREATOR', undefined), null);
});

test('warns while loading if UI5 no longer provides the private hook', () => {
    const {warnings} = loadPanel(undefined);

    assert.equal(warnings.length, 1);
});
