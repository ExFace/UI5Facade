<?php
namespace exface\UI5Facade\Facades\Elements;

use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\ColorDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\Widgets\iHaveColorScale;
use exface\Core\Interfaces\Widgets\iHaveHintScale;
use exface\Core\Interfaces\Widgets\iHaveValue;
use exface\Core\Widgets\ColorIndicator;
use exface\UI5Facade\Facades\Elements\Traits\UI5ColorClassesTrait;
use exface\UI5Facade\Facades\Interfaces\UI5ControllerInterface;
use exface\UI5Facade\Facades\UI5PropertyBinding;

/**
 * Generates sap.m.ObjectStatus for any value widget.
 * 
 * In contrast to a regular element, ObjectStatus does not have a widget prototype. Any
 * value widget can be rendered as ObjectStatus by instantiating it manually:
 * 
 * ```
 * $element = new UI5ObjectStatus($widget, $this->getFacade());
 * 
 * ```
 *
 * @author Andrej Kabachnik
 *        
 */
class UI5ObjectStatus extends UI5Display
{    
    use UI5ColorClassesTrait;
    
    protected const CSS_COLOR_CLASS = '.exf-custom-color.exf-color-[#color#]';
    protected const CSS_OBJECT_STATUS_TEXT = ' .sapMObjStatusText';
    protected const CFG_TEXT_COLOR_PREFERENCE = 'WIDGET.OBJECT_STATUS.TEXT_COLOR_PREFERENCE';
    
    private $title = null;
    
    private $inverted = false;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Value::buildJsConstructorForMainControl()
     */
    public function buildJsConstructorForMainControl($oControllerJs = 'oController')
    {
        $this->registerExternalModules($this->getController());
        $widget = $this->getWidget();
        $colorClasses = $widget->hasColorScale() ? $widget->getColorScale() : [];
        // A static non-semantic color (e.g. `"color": {"value": "red"}`) is applied via CSS class
        // just like colors from the color scale. Semantic colors are applied via `state` property.
        $staticColor = $widget instanceof ColorIndicator ? $widget->getColorStatic() : null;
        $staticCssClasses = '';
        if ($staticColor !== null && substr($staticColor, 0, 1) !== '~') {
            $colorClasses['_static'] = $staticColor;
            $staticCssClasses = ' exf-custom-color exf-color-' . str_replace($this->cssClassNameRemoveChars, '', trim($staticColor));
        }
        // Register scale and static colors in one call because registerColorClasses() replaces
        // previously registered CSS of this element
        if (! empty($colorClasses)) {
            if ($this->isInverted()) {
                $colorCss = 'background-color: [#color#]';
            } else {
                $colorCss = 'color: [#color#]';
            }
            
            $this->registerColorClasses(
                $colorClasses,
                self::CSS_COLOR_CLASS . self::CSS_OBJECT_STATUS_TEXT,
                $colorCss
            );
        }
        $cssClassesJs = $this->escapeString($this->buildCssWidgetClass() . ' ' . $this->buildCssWidgetClass() . $staticCssClasses, false, false);
        return <<<JS
        
        new sap.m.ObjectStatus("{$this->getId()}", {
            title: "{$this->escapeJsTextValue($this->getTitle())}",
            {$this->buildJsProperties()}
            {$this->buildJsPropertyValue()}
            {$this->buildJsPropertyState()}
            {$this->buildJsPropertyInverted()}
        })
        .addStyleClass('{$cssClassesJs}')
        {$this->buildJsPseudoEventHandlers()}
        
JS;
    }

    /**
     * @inheritDoc
     */
    public function registerExternalModules(UI5ControllerInterface $controller): UI5AbstractElement
    {
        $controller->addExternalModule(
            'libs.exface.exfColorTools',
            $this->getFacade()->buildUrlToSource("LIBS.EXFCOLORTOOLS.JS"),
            null,
            'exfColorTools'
        );
        
        return parent::registerExternalModules($controller);
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Value::isLabelRendered()
     */
    protected function isLabelRendered() : bool
    {
        return false;
    }
    
    /***
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Value::getRenderCaptionAsLabel()
     */
    protected function getRenderCaptionAsLabel(bool $default = true) : bool
    {
        return false;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Value::buildJsLabelWrapper()
     */
    protected function buildJsLabelWrapper($element_constructor) {
        return $element_constructor;
    }
        
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Value::buildJsPropertyWidth()
     */
    protected function buildJsPropertyWidth()
    {
        return '';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsPropertyWrapping()
     */
    protected function buildJsPropertyWrapping()
    {
        return '';
    }
    
    protected function buildJsPropertyState() : string
    {
        if ($this->getWidget() instanceof iHaveColorScale) {
            $stateJs = $this->buildJsColorValue();
        }
        
        return $stateJs ? 'state: ' . $stateJs . ',' : '';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsColorValueNoColor()
     */
    protected function buildJsColorValueNoColor() : string
    {
        return 'null';
    }
    
    /**
     *
     * @return string
     */
    protected function getTitle() : string
    {
        return $this->title ?? $this->getCaption();
    }
    
    /**
     * 
     * @param string $value
     * @return UI5ObjectStatus
     */
    public function setTitle(string $value) : UI5ObjectStatus
    {
        $this->title = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsColorCssSetter()
     */
    protected function buildJsColorCssSetter(string $oControlJs, string $sColorJs) : string
    {
        return $this->buildJsColorClassSetter($oControlJs, $sColorJs, 'exf-custom-color', 'exf-color-');
    }
    
    /**
     *
     * @return bool
     */
    protected function isInverted() : bool
    {
        return $this->inverted;
    }
    
    /**
     * 
     * @param bool $value
     * @return UI5ObjectStatus
     */
    public function setInverted(bool $value) : UI5ObjectStatus
    {
        $this->inverted = $value;
        return $this;
    }
    
    /**
     * 
     * @return string
     */
    protected function buildJsPropertyInverted() : string
    {
        return 'inverted: ' . ($this->isInverted() ? 'true' : 'false') . ',';
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsPropertyTooltip()
     */
    protected function buildJsPropertyTooltip()
    {
        if (! $this->isValueBoundToModel()) {
            return parent::buildJsPropertyTooltip();
        }

        $widget = $this->getWidget();
        $jsEmpty = $this->getValueBindingFormatter()->getJsFormatter()->getJsEmptyText('mVal');
        switch (true) {
            case ($widget instanceof iHaveHintScale) && ! $widget->getHintScale()->isEmpty():
                $scale = $widget->getHintScale();
                $value = $this->buildJsValueBinding(<<<JS
                
                    formatter: function(mVal){
                        var sHint = {$this->buildJsScaleResolver('mVal', $scale->getScaleValues(), $scale->isRangeBased())};
                        if (sHint === null || sHint === undefined) {
                            sHint = (mVal || {$jsEmpty}).toString();
                        }
                        return sHint;
                    },
JS);
                return 'tooltip: ' . $value .',';
            case $widget->isInTable() === true && $this->isValueBoundToModel():
                $value = $this->buildJsValueBinding("formatter: function(mVal){return (mVal === null || mVal === undefined) ? {$jsEmpty} : mVal.toString();},");
                return 'tooltip: ' . $value .',';
        }
        
        return parent::buildJsPropertyTooltip();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsValueSetter()
     */
    public function buildJsValueSetter($valueJs)
    {
        if (! $this->isValueBoundToModel() && $this->getWidget()->hasColorScale()) {
            $semColsJs = json_encode($this->getColorSemanticMap());
            return <<<JS
(function(mVal){
    var oControl = sap.ui.getCore().byId('{$this->getId()}');
    var mValFormatted = {$this->getFacade()->getDataTypeFormatter($this->getWidget()->getValueDataType())->buildJsFormatter('mVal')};
    var sColor = {$this->buildJsScaleResolver('mVal', $this->getWidget()->getColorScale(), $this->getWidget()->isColorScaleRangeBased())};
    var sColorVal;
    oControl.setText(mValFormatted);
    if (sColor.startsWith('~')) {
        var oColorScale = {$semColsJs};
        oControl.setState(oColorScale[sColor]);
    }
    {$this->buildJsColorCssSetter('oControl', "sColor")};
})({$valueJs})

JS;
        }
        return parent::buildJsValueSetter($valueJs);
    }

    protected function buildJsColorValue() : string
    {
        $widget = $this->getWidget();
        if (! ($widget instanceof ColorIndicator)) {
            return parent::buildJsColorValue();
        }
        
        $widgetColorBinding = $widget->getColorBinding();
        $ui5ColorBinding = new UI5PropertyBinding($this, 'state', $widgetColorBinding);
        if (! $ui5ColorBinding->isBoundToModel()) {
            // Static semantic colors are set via `state`, other static colors via CSS class
            // in buildJsConstructorForMainControl()
            $staticColor = $widget->getColorStatic();
            $semCols = $this->getColorSemanticMap();
            $value = ($staticColor !== null && array_key_exists($staticColor, $semCols)) ? json_encode($semCols[$staticColor]) : '';
        } else {
            $semColsJs = json_encode($this->getColorSemanticMap());
            if ($widget->hasColorScale()) {
                $colorResolverJs = $this->buildJsScaleResolver('value', $widget->getColorScale(), $widget->isColorScaleRangeBased());
            } else {
                // TODO how to handle color values coming from data - e.g. a formula calculating color
                $colorResolverJs = '(value || "")';
            }
            $formatterJs = <<<JS
                formatter: function(value){
                    var sColor = {$colorResolverJs};
                    var sValueColor;
                    var oCtrl = this;
                    
                    if (sColor.startsWith('~')) {
                        var oColorScale = {$semColsJs};
                        {$this->buildJsColorCssSetter('oCtrl', 'null')}
                        return oColorScale[sColor];
                    } else {
                        {$this->buildJsColorCssSetter('oCtrl', 'sColor')}
                        return {$this->buildJsColorValueNoColor()};
                    }
                }
                
JS;
            $value = $ui5ColorBinding->buildJsModelBinding($formatterJs);
        }
        return $value;
    }

    /**
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsValueBindingOptions()
     */
    public function buildJsValueBindingOptions()
    {
        $widget = $this->getWidget();
        // Make sure, booleans are formatted as yes/no and not as icons, which is default
        // for UI Display widgets.
        if ($widget instanceof iHaveValue && ($type = $widget->getValueDataType()) instanceof BooleanDataType) {
            return <<<JS

                formatter: function(value) {
                    switch (true) {
                        case value === null || value === undefined || value === '':
                            return null;
                        case value === "1" || value === "true" || value === 1 || value === true:
                            return {$this->escapeString($type->format(true))};
                        default:
                            return {$this->escapeString($type->format(false))};
                    }
                },
JS;
        }
        return $this->getValueBindingFormatter()->buildJsBindingProperties();
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Display::buildJsValueBindingPropertyName()
     */
    public function buildJsValueBindingPropertyName() : string
    {
        // Make sure the value binding ist always `text` and not `src` for booleans because
        // the ObjectStatus does not show booleans as icons
        return 'text';
    }

    /**
     * @inheritDoc
     * @see UI5ColorClassesTrait::colorToCss()
     */
    protected function colorToCss(string $color, string $value, string $selector, string $properties): string
    { 
        $text = ColorDataType::pickTextColorForBackgroundColor($color, $this->getTextColorPreference());
        
        return $this->buildCssClasses(
            ['color' => $color, 'value' => $value, 'text' => $text],
            [
                $selector => $properties,
                self::CSS_COLOR_CLASS . ' > span' => 'color: [#text#] !important'
            ]
        );
    }

    /**
     * @inheritDoc
     */
    protected function buildJsColorClassInjector(string $colorJs = 'sColor', string $colorSuffixJs = 'sColorClassSuffix'): string
    {
        $class = StringDataType::replacePlaceholders(self::CSS_COLOR_CLASS, ['color' => '%COLOR%']);

        $color = $this->isInverted() ? 'background-color: [#color#]' : 'color: [#color#]';
        $cssTemplate = $this->buildCssClasses(
            ['color' => '#%COLOR%', 'text' => '%TEXT%'], 
            [ 
                $class . self::CSS_OBJECT_STATUS_TEXT => $color,
                $class . ' > span' => 'color: [#text#] !important'
            ]
        );

        return <<<JS

        (function (sColor, sSuffix) {
            var classId = 'free_color_' + sSuffix;
            var jqTag = $('#' + classId);
            if (jqTag.length === 0) {
                var sTextColor = exfColorTools.pickTextColorForBackgroundColor(sColor, {$this->getTextColorPreference()});
                var text = ('{$cssTemplate}')
                    .replace(/#%COLOR%/g, sColor)
                    .replace(/%COLOR%/g, sSuffix)
                    .replace(/%TEXT%/g, sTextColor);
                
                $('head').append($('<style type="text/css" id="' + classId + '"></style>').text(text));
            }
        })({$colorJs}, $colorSuffixJs)
JS;
    }

    /**
     * @return float
     */
    protected function getTextColorPreference() : float
    {
        $cfg = $this->getWorkbench()->getApp('exface.UI5Facade')->getConfig();
        if($cfg->hasOption(self::CFG_TEXT_COLOR_PREFERENCE)) {
            return $cfg->getOption(self::CFG_TEXT_COLOR_PREFERENCE);
        }
        
        return 0.5;
    }
}