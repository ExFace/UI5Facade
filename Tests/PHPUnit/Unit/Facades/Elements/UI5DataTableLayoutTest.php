<?php

namespace exface\UI5Facade\Tests\PHPUnit\Unit\Facades\Elements;

use exface\Core\Widgets\DataTable;
use exface\Core\Widgets\DataTree;
use exface\Core\Widgets\Gantt;
use exface\UI5Facade\Facades\Elements\UI5DataTable;
use exface\UI5Facade\Facades\Elements\UI5DataTree;
use exface\UI5Facade\Facades\Elements\UI5Gantt;
use exface\UI5Facade\Facades\Interfaces\UI5ControllerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers the JavaScript calls generated for the layout logic of `sap.ui.table.Table`.
 *
 * The logic itself lives in `Facades/js/exfTableLayout.js` and is tested with the Node tests in
 * `Tests/JavaScript/UI5DataTable*.test.mjs`. These tests make sure, the PHP elements wire it up
 * correctly - without a workbench or metamodel.
 *
 * The elements are partial mocks without constructor, because the tested code generators only need
 * the widget, the id and the controller. Most tests only replace these methods and do not verify calls,
 * so mock objects without expectations are allowed here explicitly.
 */
#[AllowMockObjectsWithoutExpectations]
class UI5DataTableLayoutTest extends TestCase
{
    /**
     * Creates a code-generation fixture without initializing the application lifecycle.
     *
     * @param class-string<UI5DataTable> $class Element class to create (UI5DataTable or a subclass)
     * @param bool $autoColumnWidth Value of `auto_column_width` of the widget
     * @param bool $isUiTable Whether the element renders a `sap.ui.table.Table`
     * @param string[] $extraMethods additional methods to replace in the element
     * @return MockObject&UI5DataTable the element with a stubbed widget, id and controller
     */
    private function createElement(
        string $class = UI5DataTable::class,
        bool $autoColumnWidth = true,
        bool $isUiTable = true,
        array $extraMethods = []
    ) : MockObject {
        $widgetClass = match (true) {
            is_a($class, UI5Gantt::class, true) => Gantt::class,
            is_a($class, UI5DataTree::class, true) => DataTree::class,
            default => DataTable::class
        };
        $widget = $this->createStub($widgetClass);
        $widget->method('getAutoColumnWidth')->willReturn($autoColumnWidth);
        $element = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(array_merge(['getWidget', 'getId', 'isUiTable', 'getController'], $extraMethods))
            ->getMock();
        $element->method('getWidget')->willReturn($widget);
        $element->method('getId')->willReturn('table');
        $element->method('isUiTable')->willReturn($isUiTable);
        $element->method('getController')->willReturn($this->createStub(UI5ControllerInterface::class));
        return $element;
    }

    /**
     * Calls a protected code generator of the element.
     *
     * @param object $element The element to call the method on
     * @param string $method Name of the protected method
     * @param mixed ...$args Arguments passed to the method
     * @return string The generated JavaScript
     */
    private function invoke(object $element, string $method, ...$args) : string
    {
        $reflection = new ReflectionMethod($element, $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($element, ...$args);
    }

    /**
     * The controller method `resizeColumns` must pass the given JS expressions to the layout logic -
     * subclasses like `UI5Gantt` wrap the result and use their own variable names.
     */
    public function testColumnResizePassesGivenExpressionsToLayoutLogic() : void
    {
        $js = $this->invoke($this->createElement(), 'buildJsUiTableColumnResize', 'oMyTable', 'oMyModel');

        self::assertStringContainsString('exfTableLayout.resizeColumns(oMyTable, oMyModel)', $js);
    }

    /**
     * Tables with `auto_column_width: false` must not get any column optimization.
     */
    public function testColumnResizeIsEmptyWithoutAutomaticColumnWidth() : void
    {
        self::assertSame('', $this->invoke($this->createElement(UI5DataTable::class, false), 'buildJsUiTableColumnResize', 'oTable', 'oModel'));
    }

    /**
     * A new busy phase must cancel the automatic end of a busy state started by the layout logic,
     * but only for the table itself - not for the global busy indicator or responsive tables.
     */
    public function testBusyIconShowCancelsPendingLayoutBusyOfUiTables() : void
    {
        $js = $this->createElement()->buildJsBusyIconShow();
        $cancelPos = strpos($js, 'exfTableLayout.cancelBusy(sap.ui.getCore().byId("table"));');
        $showPos = strpos($js, 'setBusy(true)');
        self::assertNotFalse($cancelPos);
        self::assertNotFalse($showPos);
        self::assertLessThan($showPos, $cancelPos, 'The pending end must be cancelled before the table is set busy.');

        self::assertStringNotContainsString('exfTableLayout', $this->createElement()->buildJsBusyIconShow(true));
        self::assertStringNotContainsString('exfTableLayout', $this->createElement(UI5DataTable::class, true, false)->buildJsBusyIconShow());
    }

    /**
     * Regular tables adapt their row height to wrapping cells, so the layout must also be updated when the
     * container is resized - even if UI5 does not fire `rowsUpdated` then.
     */
    public function testTableAdjustsRowHeightAndRegistersResizeHooks() : void
    {
        $element = $this->createElement(UI5DataTable::class, true, true, ['hasFixedRowHeight', 'addOnResizeScript', 'registerResizeListeners']);
        $element->expects(self::once())->method('addOnResizeScript')->with(self::stringContains("exfTableLayout.update(sap.ui.getCore().byId('table'))"));
        $element->expects(self::once())->method('registerResizeListeners');

        $js = $this->invoke($element, 'buildJsPropertyRowsUpdated');

        self::assertStringContainsString('exfTableLayout.onRowsUpdated(', $js);
        self::assertStringContainsString('bAdjustRowHeight: true', $js);
    }

    /**
     * The Gantt table rows must stay aligned with the chart rows: the layout logic must keep the row height
     * and needs no resize hooks for it, but the columns are still optimized.
     */
    public function testGanttKeepsRowHeightButOptimizesColumns() : void
    {
        $element = $this->createElement(UI5Gantt::class, true, true, ['hasFixedRowHeight', 'addOnResizeScript', 'registerResizeListeners']);
        $element->expects(self::never())->method('addOnResizeScript');
        $element->expects(self::never())->method('registerResizeListeners');

        $js = $this->invoke($element, 'buildJsPropertyRowsUpdated');

        self::assertStringContainsString('exfTableLayout.onRowsUpdated(', $js);
        self::assertStringContainsString('bAdjustRowHeight: false', $js);
        self::assertStringContainsString('fnResizeColumns:', $js);
    }

    /**
     * Calling the generator twice must not register the resize hooks twice.
     */
    public function testResizeHooksAreRegisteredOnlyOnce() : void
    {
        $element = $this->createElement(UI5DataTable::class, true, true, ['hasFixedRowHeight', 'addOnResizeScript', 'registerResizeListeners']);
        $element->expects(self::once())->method('addOnResizeScript');
        $element->expects(self::once())->method('registerResizeListeners');

        $first = $this->invoke($element, 'buildJsPropertyRowsUpdated');
        $second = $this->invoke($element, 'buildJsPropertyRowsUpdated');

        self::assertSame($first, $second, 'The generated property must not depend on the number of calls.');
    }

    /**
     * The TreeTable must hand its `rowsUpdated` event to the layout logic like regular tables - otherwise
     * its columns are only optimized by the fallback timer of `exfTableLayout`.
     *
     * The constructor of the TreeTable calls many other generators, which need a full widget and
     * controller. They are replaced by empty doubles here, because only the placement of the generated
     * `rowsUpdated` property is under test. Add a method here if the constructor starts to call a new one.
     */
    public function testTreeTableUsesLayoutLogicOnRowsUpdated() : void
    {
        $element = $this->createElement(UI5DataTree::class, true, true, [
            'initConfiguratorControl',
            'buildJsOnCloseScript',
            'buildJsProperties',
            'buildJsPropertyMinAutoRowCount',
            'registerUiTableFixedColumns',
            'buildJsPropertySelectionChange',
            'buildJsColumnsForUiTable',
            'getIdOfNoDataOverlay',
            'buildJsHeaderFilterFunctions',
            'buildJsClickHandlers',
            'buildJsPseudoEventHandlers',
            'buildJsPropertyRowsUpdated'
        ]);
        $element->expects(self::once())->method('buildJsPropertyRowsUpdated')->willReturn('/* ROWS_UPDATED */');

        $js = $element->buildJsConstructorForTreeTable();

        self::assertStringContainsString('new sap.ui.table.TreeTable(', $js);
        self::assertStringContainsString('/* ROWS_UPDATED */', $js);
    }
}
