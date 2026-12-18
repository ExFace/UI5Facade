<?php

namespace exface\UI5Facade\Tests\PHPUnit\Integration\Facades\Elements;

use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Interfaces\Actions\iDeleteData;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\UiPageInterface;
use exface\Core\Widgets\Button;
use exface\Core\Widgets\DataColumn;
use exface\Core\Widgets\DataTable;
use exface\Core\Widgets\DataTree;
use exface\Core\Widgets\MenuButton;
use exface\UI5Facade\Facades\Elements\UI5Button;
use exface\UI5Facade\Facades\Elements\UI5DataTable;
use exface\UI5Facade\Facades\Elements\UI5DataTree;
use exface\UI5Facade\Facades\Interfaces\UI5ServerAdapterInterface;
use exface\UI5Facade\Facades\UI5Facade;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Runs generated delete-success callbacks without a database or Workbench.
 */
class UI5DataTableDeleteSelectionTest extends TestCase
{
    /**
     * Captures the real button callback while stubbing unrelated rendering and transport.
     */
    private function buildSuccessCallback(UI5DataTable $element, ActionInterface $action): string
    {
        $page = $this->createStub(UiPageInterface::class);
        $widget = $this->createStub(Button::class);
        $widget->method('getPage')->willReturn($page);
        $widget->method('hasAction')->willReturn(true);
        $widget->method('getAction')->willReturn($action);
        $widget->method('getInputWidget')->willReturn($element->getWidget());
        $widget->method('getRefreshWidgetIds')->willReturn([]);
        $widget->method('getResetWidgetIds')->willReturn([]);
        $page->method('getWidgetRoot')->willReturn($widget);
        $menu = $this->createStub(MenuButton::class);
        $menu->method('getButtons')->willReturn([$widget]);
        $element->getWidget()->method('getButtons')->willReturn([$menu]);
        $facade = $this->createStub(UI5Facade::class);
        $element->method('getFacade')->willReturn($facade);
        $callback = '';
        $adapter = $this->createStub(UI5ServerAdapterInterface::class);
        $adapter->method('buildJsServerRequest')->willReturnCallback(
            function ($action, $model, $params, $onLoaded) use (&$callback) {
                $callback = $onLoaded;
                return '';
            }
        );
        $button = $this->getMockBuilder(UI5Button::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getWidget', 'getInputElement', 'getFacade', 'getServerAdapter',
                'buildJsBusyIconHide', 'buildJsBusyIconShow', 'buildJsCloseDialog',
                'buildJsResetWidgets', 'buildJsShowMessageSuccess', 'buildJsUndoUrl',
                'buildJsRequestDataCheckSize', 'getAjaxPostSizeMax', 'buildJsRequestCommonParams'
            ])
            ->getMock();
        $button->method('getWidget')->willReturn($widget);
        $button->method('getInputElement')->willReturn($element);
        $button->method('getFacade')->willReturn($facade);
        $button->method('getServerAdapter')->willReturn($adapter);
        $facade->method('getElement')->willReturn($button);
        $element->buildJsConstructor();
        $element->buildJsConstructor();
        (new ReflectionMethod(UI5Button::class, 'buildJsClickCallServerAction'))->invoke($button, $action, 'params.data');
        return $callback;
    }

    /**
     * Table and tree deletes prune only submitted UIDs, regardless of navigation saving.
     */
    public function testDeletePrunesOnlySubmittedUidsFromSelection(): void
    {
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getId')->willReturn('machine');
        $object->method('isExactly')->willReturn(true);
        $action = $this->createStub(iDeleteData::class);
        $action->method('getMetaObject')->willReturn($object);
        $column = $this->createStub(DataColumn::class);
        $column->method('getDataColumnName')->willReturn('Id');
        $callbacks = [];
        foreach ([UI5DataTable::class => DataTable::class, UI5DataTree::class => DataTree::class] as $elementClass => $widgetClass) {
            foreach ([false, true] as $saveOnNavigation) {
                foreach ([false, true] as $multiSelect) {
                    $case = ['multiSelect' => $multiSelect];
                    foreach (['delete' => $action, 'otherAction' => $this->createStub(ActionInterface::class)] as $key => $buttonAction) {
                        $widget = $this->createStub($widgetClass);
                        $widget->method('getMetaObject')->willReturn($object);
                        $widget->method('getMultiSelect')->willReturn($multiSelect);
                        $widget->method('isMultiSelectSavedOnNavigation')->willReturn($saveOnNavigation);
                        $widget->method('hasUidColumn')->willReturn(true);
                        $widget->method('getUidColumn')->willReturn($column);
                        $element = $this->getMockBuilder($elementClass)
                            ->disableOriginalConstructor()
                            ->onlyMethods([
                                'getId', 'getWidget', 'getFacade', 'buildJsConstructorViaTrait',
                                'buildJsBusyIconShow', 'buildJsValidator', 'buildJsValidationError'
                            ])
                            ->getMock();
                        $element->method('getId')->willReturn('machineTable');
                        $element->method('getWidget')->willReturn($widget);
                        $case[$key] = $this->buildSuccessCallback($element, $buttonAction);
                    }
                    $callbacks[] = $case;
                }
            }
        }
        $callbacksJs = json_encode($callbacks, JSON_THROW_ON_ERROR);
        $script = <<<JS
            const assert = require('node:assert/strict');
            for (const oCase of {$callbacksJs}) {
                const aInitial = [{Id: 0}, {Id: 'other-page'}, {Id: 'keep'}, {Label: 'no UID'}];
                let aSelected = aInitial;
                let bTableExists = true;
                let iSelectionUpdates = 0;
                const $ = () => ({trigger() {}});
                const document = {};
                const oModel = {
                    getProperty: sPath => aSelected,
                    setProperty(sPath, aRows) {
                        assert.equal(sPath, '/rows');
                        iSelectionUpdates++;
                        aSelected = aRows;
                    }
                };
                const sap = {ui: {getCore: () => ({byId: sId =>
                    bTableExists && sId === 'machineTable'
                        ? {getModel: sName => {
                            assert.equal(sName, 'selections');
                            return oModel;
                        }} : undefined
                })}};
                const fnUpdate = (sCallback, oData, bSuccess = true) => {
                    const params = {data: oData};
                    const oResultModel = {
                        getProperty: sPath => sPath === '/success' && bSuccess ? 'OK' : undefined,
                        getData: () => ({})
                    };
                    eval(sCallback);
                };
                fnUpdate(oCase.delete, {oId: 'different-object', rows: [{Id: 0}]});
                assert.equal(aSelected, aInitial);
                fnUpdate(oCase.delete, {oId: 'machine', rows: [{Id: 0}]}, false);
                assert.equal(aSelected, aInitial);
                fnUpdate(oCase.otherAction, {oId: 'machine', rows: [{Id: 0}]});
                assert.equal(aSelected, aInitial);
                fnUpdate(oCase.delete, {oId: 'machine', rows: [{Id: 0}, {Id: 'other-page'}, {Id: null}, {}]});
                const aExpected = oCase.multiSelect ? [{Id: 'keep'}, {Label: 'no UID'}] : aInitial;
                assert.deepEqual(aSelected, aExpected);
                assert.equal(iSelectionUpdates, oCase.multiSelect ? 1 : 0, 'Repeated construction must not duplicate cleanup');
                fnUpdate(oCase.delete, {oId: 'machine', rows: [{Id: 'keep'}]});
                assert.deepEqual(aSelected, oCase.multiSelect ? [{Label: 'no UID'}] : aInitial);
                aSelected = [{Id: 'last-row'}];
                fnUpdate(oCase.delete, {oId: 'machine', rows: [{Id: 'last-row'}]});
                assert.deepEqual(aSelected, oCase.multiSelect ? [] : [{Id: 'last-row'}]);
                bTableExists = false;
                fnUpdate(oCase.delete, {oId: 'machine', rows: [{Id: 'last-row'}]});
            }
JS;
        $process = proc_open(['node', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process, 'Node must be available for the integration suite.');
        try {
            fwrite($pipes[0], $script);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
        } finally {
            $exitCode = proc_close($process);
        }
        self::assertSame(0, $exitCode, $output . $errors);
    }
}
