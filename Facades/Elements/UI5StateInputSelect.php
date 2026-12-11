<?php
namespace exface\UI5Facade\Facades\Elements;

/**
 * Renders a StateInputSelect as ComboBox offering only states reachable from the current one if `exclude_invalid_options` is set.
 * 
 * The view is generated before the prefill data is loaded, so the current state is not known at 
 * that time. All options are rendered and the restriction is applied in the browser every time 
 * the prefill is loaded. The options are restored right before a new prefill is loaded to make
 * sure the new value finds its item.
 * 
 * The reference state is the one loaded by the prefill - not the value currently selected. 
 * This means, changing the selection does not change the list of options. If there is no 
 * state in the prefill data (new object), the default state of the StateMachineBehavior is used.
 * 
 * @method \exface\Core\Widgets\StateInputSelect getWidget()
 */
class UI5StateInputSelect extends UI5InputSelect
{
    private $optionsFilterRegistered = false;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5InputSelect::buildJsConstructorForMainControl()
     */
    public function buildJsConstructorForMainControl($oControllerJs = 'oController')
    {
        $this->registerOptionsFilter();
        return parent::buildJsConstructorForMainControl($oControllerJs);
    }
    
    /**
     * Registers scripts to restrict the options to reachable states initially and whenever the prefill is loaded
     * 
     * @return void
     */
    protected function registerOptionsFilter() : void
    {
        $widget = $this->getWidget();
        if ($this->optionsFilterRegistered === true || $widget->getMultiSelect() === true || $widget->getReachableStateIds() === null) {
            return;
        }
        $this->optionsFilterRegistered = true;
        
        if ($this->isValueBoundToModel()) {
            $controller = $this->getController();
            $pathJs = json_encode($this->getValueBindingPath());
            // Reset the options before loading new prefill data to make sure the new value has its item
            $controller->addOnPrefillBeforeLoadScript($this->buildJsOptionsFilter('null', false));
            $controller->addOnPrefillDataChangedScript($this->buildJsOptionsFilter(
                "(oCombo.getModel() ? oCombo.getModel().getProperty({$pathJs}) : null)",
                true
            ));
            $currentStateJs = 'null';
        } else {
            $currentStateJs = json_encode($widget->getValueWithDefaults());
        }
        $this->getController()->addOnInitScript($this->buildJsOptionsFilter($currentStateJs, true));
    }
    
    /**
     * Returns a JS snippet to show only options reachable from the given state (or all options if $filter is FALSE)
     * 
     * Only options, that are not selected, are removed and re-added. Removing the selected item would 
     * reset the selection and thus the bound value.
     * 
     * @param string $currentStateJs JS expression yielding the current state id
     * @param bool $filter
     * @return string
     */
    protected function buildJsOptionsFilter(string $currentStateJs, bool $filter) : string
    {
        $widget = $this->getWidget();
        $reachableJs = json_encode((object) $widget->getReachableStateIds());
        $defaultStateJs = json_encode($widget->getDefaultStateId());
        $nullKeyJs = json_encode(EXF_LOGICAL_NULL);
        $filterJs = $filter ? 'true' : 'false';
        
        return <<<JS

        (function(){
            var oCombo = sap.ui.getCore().byId("{$this->getId()}");
            if (! oCombo) return;
            var mState = {$currentStateJs};
            var oReachable = {$reachableJs};
            var sState = (mState === undefined || mState === null || mState === '') ? {$defaultStateJs} : String(mState);
            var aReachable = {$filterJs} ? oReachable[sState] : undefined;
            var sSelectedKey = oCombo.getSelectedKey();
            
            if (! oCombo._exfAllItems) {
                oCombo._exfAllItems = oCombo.getItems().filter(function(oItem){ return oItem._exfFallbackItem !== true; });
            }
            
            function isAllowed(oItem) {
                var sKey = oItem.getKey();
                if (aReachable === undefined || sKey === '' || sKey === {$nullKeyJs} || sKey === sSelectedKey) return true;
                return sKey.split(',').some(function(sId){ return aReachable.indexOf(sId.trim()) !== -1; });
            }
            
            oCombo._exfAllItems.forEach(function(oItem, i){
                var bPresent = oCombo.indexOfItem(oItem) !== -1;
                var bAllowed = isAllowed(oItem);
                if (bAllowed && ! bPresent) {
                    var iPos = oCombo._exfAllItems.slice(0, i).filter(function(oPrev){ return oCombo.indexOfItem(oPrev) !== -1; }).length;
                    oCombo.insertItem(oItem, iPos);
                } else if (! bAllowed && bPresent) {
                    oCombo.removeItem(oItem);
                }
            });
        })()
JS;
    }
}
