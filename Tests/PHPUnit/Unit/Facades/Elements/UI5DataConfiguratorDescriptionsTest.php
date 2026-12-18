<?php

namespace exface\UI5Facade\Tests\PHPUnit\Unit\Facades\Elements;

use exface\Core\Widgets\DataColumn;
use exface\Core\Widgets\DataConfigurator;
use exface\Core\Widgets\DataTable;
use exface\UI5Facade\Facades\Elements\UI5DataConfigurator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once dirname(__DIR__, 5) . '/../core/CommonLogic/Constants.php';

/**
 * Covers descriptions passed to the UI5 data configurator models.
 */
#[AllowMockObjectsWithoutExpectations]
class UI5DataConfiguratorDescriptionsTest extends TestCase
{
    /**
     * The columns model exposes the column hints provided by Core, keyed by the widget id of the column - so
     * columns with the same data column name keep their own hints.
     */
    public function testColumnsModelUsesCoreColumnHints() : void
    {
        $columns = [];
        foreach (['col_first' => 'Created by', 'col_second' => 'Created by', 'col_third' => 'Number'] as $id => $caption) {
            $column = $this->createStub(DataColumn::class);
            $column->method('getId')->willReturn($id);
            $column->method('getCaption')->willReturn($caption);
            $column->method('getDataColumnName')->willReturn($id === 'col_third' ? 'NUMBER' : 'CREATOR');
            $columns[] = $column;
        }

        $widget = $this->createStub(DataConfigurator::class);
        $widget->method('getColumnsIncludingOptional')->willReturn($columns);
        $widget->method('getColumnHints')->willReturn([
            'col_first' => 'The user who created the record',
            'col_second' => 'The current editor of the record'
        ]);

        $facade = new class {
            public function getElement($widget) : object
            {
                return new class {
                    public function getId() : string
                    {
                        return 'column';
                    }
                };
            }
        };
        $element = $this->createElement($widget, $facade);

        $model = json_decode($this->invoke($element, 'buildJsonModelForColumns'), true);

        self::assertSame('The user who created the record', $model[0]['description']);
        self::assertSame('The current editor of the record', $model[1]['description']);
        self::assertNull($model[2]['description']);
    }

    /**
     * The searchables model renders the hints provided by Core for every searchable alias.
     */
    public function testSearchablesModelUsesCoreHints() : void
    {
        $widget = $this->createStub(DataConfigurator::class);
        $widget->method('getFilterableAttributes')->willReturn([
            'CREATOR' => 'Created by',
            'NUMBER' => 'Number'
        ]);
        $widget->method('getFilterableAttributeHints')->willReturn(['CREATOR' => 'Filter by the creator name']);

        $element = $this->createElement($widget);
        $searchables = json_decode($this->invoke($element, 'buildJsonModelForSearchables'), true);

        self::assertSame('Filter by the creator name', $searchables[0]['hint']);
        self::assertNull($searchables[1]['hint']);
    }

    /**
     * The sortables model keeps attributes with the same caption apart and renders the hints provided by Core.
     */
    public function testSortablesModelUsesCoreHints() : void
    {
        $widget = $this->createStub(DataConfigurator::class);
        $widget->method('getSortableAttributes')->willReturn([
            'CREATOR' => 'Created by',
            'CREATED_BY' => 'Created by'
        ]);
        $widget->method('getSortableAttributeHints')->willReturn(['CREATOR' => 'The user who created the record']);

        $element = $this->createElement($widget);
        $sortables = json_decode($this->invoke($element, 'buildJsonModelForSortables'), true);

        self::assertSame(['CREATOR', 'CREATED_BY'], array_column($sortables, 'attribute_alias'));
        self::assertSame('The user who created the record', $sortables[0]['hint']);
        self::assertNull($sortables[1]['hint']);
    }

    /**
     * Creates a configurator element without starting a Workbench.
     *
     * @param DataConfigurator $widget
     * @param object|null $facade
     * @return UI5DataConfigurator
     */
    private function createElement(DataConfigurator $widget, ?object $facade = null) : UI5DataConfigurator
    {
        $methods = ['getWidget', 'hasTabColumns'];
        if ($facade !== null) {
            $methods[] = 'getFacade';
        }

        $element = $this->getMockBuilder(UI5DataConfigurator::class)
            ->disableOriginalConstructor()
            ->onlyMethods($methods)
            ->getMock();
        $element->method('getWidget')->willReturn($widget);
        $element->method('hasTabColumns')->willReturn(true);
        if ($facade !== null) {
            $element->method('getFacade')->willReturn($facade);
        }

        return $element;
    }

    /**
     * Invokes a protected configurator code generator.
     *
     * @param UI5DataConfigurator $element
     * @param string $method
     * @return string
     */
    private function invoke(UI5DataConfigurator $element, string $method) : string
    {
        $reflection = new ReflectionMethod($element, $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($element);
    }
}
