<?php
namespace exface\UI5Facade\Facades\Elements;

use exface\Core\Facades\AbstractAjaxFacade\Elements\JsInputCustomTrait;
use exface\UI5Facade\Facades\Interfaces\UI5ControllerInterface;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\Widgets\iFillEntireContainer;

/**
 * Creates a sap.ui.core.HTML for InputCustom widgets
 * 
 * @method \exface\Core\Widgets\InputCustom getWidget()
 * 
 * @author Andrej Kabachnik
 *
 */
class UI5InputCustom extends UI5Input
{
    use JsInputCustomTrait;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5Input::buildJsConstructorForMainControl()
     */
    public function buildJsConstructorForMainControl($oControllerJs = 'oController')
    {
        $widget = $this->getWidget();
        $controller = $this->getController();
        
        foreach ($this->getWidget()->getScriptVariables() as $varName => $initVal) {
            $controller->addDependentObject($varName, $this, $initVal);
            $controllerVar = $controller->buildJsDependentObjectGetter($varName, $this);
            $this->getWidget()->setScriptVariablePlaceholder($varName, $controllerVar);
        }
        
        $this->registerExternalModules($this->getController());
        
        $initJs = $widget->getScriptToInit() ?? '';
        $initPropsJs = '';
        if (! $this->isValueBoundToModel() && ($value = $widget->getValueWithDefaults()) !== null) {
            $initPropsJs = ($widget->getScriptToSetValue(json_encode($value)) ?? '');
        } else {
            $initPropsJs = <<<JS

            var oValueBinding = new sap.ui.model.Binding(sap.ui.getCore().byId('{$this->getId()}').getModel(), '{$this->getValueBindingPath()}', sap.ui.getCore().byId('{$this->getId()}').getModel().getContext('{$this->getValueBindingPath()}'));
            oValueBinding.attachChange(function(oEvent){
                var mVal = sap.ui.getCore().byId('{$this->getId()}').getModel().getProperty('{$this->getValueBindingPath()}');
                // Do not update if the model does not have this property
                if (mVal === undefined) {
                    return;
                }
                {$widget->getScriptToSetValue("mVal")}
            });

JS;
        }
        
        if ($this->getWidget()->isDisabled()) {
            $initPropsJs .= $this->buildJsSetDisabled(true);
        }
        
        if (null !== $css = $this->getWidget()->getCss()) {
            $css = StringDataType::replaceLineBreaks($css, ' ');
            $appendCssJs = "$('head').append($('<style id=\"{$this->getId()}_css\">{$css}</style>'));";
        }
        
        $html = <<<JS

        new sap.ui.core.HTML("{$this->getId()}", {
            content: "{$this->escapeJsTextValue($widget->getHtml())}",
            afterRendering: function() {
                
                {$initJs}
                {$initPropsJs}
                if ($('#{$this->getId()}_css').length === 0) {
                    $appendCssJs
                }
                // The ResizeHandler only accepts controls or DOM nodes - skip elements like FormElement
                var oResizeParent = sap.ui.getCore().byId('{$this->getId()}').getParent();
                while (oResizeParent && ! (oResizeParent instanceof sap.ui.core.Control)) {
                    oResizeParent = oResizeParent.getParent();
                }
                if (oResizeParent) {
                    sap.ui.core.ResizeHandler.register(oResizeParent, function(){
                        {$widget->getScriptToResize()}
                    });
                }
            }
        })

JS;
        if (! $widget->hasToolbars()) {
            return $html;
        }

        $items = [];
        foreach ($widget->getToolbars() as $toolbar) {
            $items[] = $this->getFacade()->getElement($toolbar)->buildJsConstructor($oControllerJs);
        }
        $fill = $widget instanceof iFillEntireContainer;
        $items[] = $fill ? $html . ".setLayoutData(new sap.m.FlexItemData({growFactor: 1, minHeight: '0px'}))" : $html;
        return 'new sap.m.VBox({width: "100%", fitContainer: ' . $this->escapeBool($fill)
            . ', items: [' . implode(",\n", $items) . ']})';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5AbstractElement::registerExternalModules()
     */
    public function registerExternalModules(UI5ControllerInterface $controller) : UI5AbstractElement
    {
        foreach ($this->getWidget()->getIncludeJs() as $nr => $url) {
            $controller->addExternalModule('libs.exface.custom.' . $this->buildJsFunctionPrefix() . $nr, $url);
        }
        foreach ($this->getWidget()->getIncludeCss() as $url) {
            $controller->addExternalCss($url);
        }
        foreach ($this->getWidget()->getIncludeJsModules() as $i => $url) {
            $id = md5($url) . '_' . ($i + 1);
            $html = '<script id="' . $id . '" type="module" src="' . $url . '"></script>';
            $controller->addOnInitScript(<<<JS

        if ($('#{$id}').length === 0) {
            $('head').append('{$html}');
        }
JS);
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     * @see UI5Value::registerLiveReferenceAtLinkedElement()
     */
    public function registerLiveReferenceAtLinkedElement()
    {
        parent::registerLiveReferenceAtLinkedElement();
        $this->registerLiveReferencesAtCustomLinks();
        return $this;
    }
}