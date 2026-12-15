<?php
namespace exface\UI5Facade\Facades\Elements;

use exface\UI5Facade\Facades\Elements\Traits\UI5DataElementTrait;
use exface\UI5Facade\Facades\Interfaces\UI5DataElementInterface;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\UI5Facade\Facades\Elements\ServerAdapters\UI5FacadeServerAdapter;
use exface\UI5Facade\Facades\Elements\Traits\UI5JExcelTrait;

class UI5DataSpreadSheet extends UI5AbstractElement implements UI5DataElementInterface
{   
    use UI5JExcelTrait, UI5DataElementTrait {
        UI5DataElementTrait::buildJsDataResetter as buildJsDataResetterViaTrait;
        UI5DataElementTrait::buildJsDataLoaderOnLoaded as buildJsDataLoaderOnLoadedViaTrait;
        UI5DataElementTrait::buildJsDataLoaderParams as buildJsDataLoaderParamsViaTrait;
        UI5DataElementTrait::buildJsCallFunction as buildJsCallFunctionViaUI5DataDataElementTrait;
        UI5JExcelTrait::buildJsIsCellRequired insteadof UI5DataElementTrait;
        UI5JExcelTrait::buildJsDataResetter as buildJsJExcelResetter;
        UI5JExcelTrait::buildJsDataGetter as buildJsJExcelDataGetter;
        UI5JExcelTrait::buildJsValueGetter insteadof UI5DataElementTrait;
        UI5JExcelTrait::validateValueGetterCoordinate insteadof UI5DataElementTrait;
        UI5JExcelTrait::registerExternalModules insteadof UI5DataElementTrait;
        UI5JExcelTrait::buildJsChangesGetter insteadof UI5DataElementTrait;
        UI5JExcelTrait::buildJsDataSetter insteadof UI5DataElementTrait;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5AbstractElement::buildJsConstructor()
     */
    public function buildJsConstructorForControl($oControllerJs = 'oController') : string
    {
        $this->getFacade()->getElement($this->getWidget()->getConfiguratorWidget())->registerFiltersWithApplyOnChange($this);
        
        $this->registerReferencesAtLinkedElements();
        
        $controller = $this->getController();
        $this->registerControllerMethods($controller);
        $this->registerExternalModules($controller);
        
        $table = <<<JS
        
                new sap.ui.core.HTML("{$this->getId()}", {
                    content: "<div id=\"{$this->getId()}\"><div id=\"{$this->getId()}_jexcel\" class=\"{$this->buildCssElementClass()} exf-spreadsheet-container sapUiTable\"></div></div>",
                    afterRendering: function(oEvent) {
                        {$this->buildJsDestroy()};
                        {$this->buildJsJExcelInit()};
                        {$this->buildJsRefresh()};
                        {$this->buildJsFixOverflowVisibility()}
                    }
                })
                
JS;
                            
        return $this->buildJsPanelWrapper($table, $oControllerJs) . ".addStyleClass('sapUiNoContentPadding exf-panel-no-border')";
    }
    
    /**
     *
     * {@inheritdoc}
     * @see UI5DataElementTrait::buildJsDataLoaderOnLoaded()
     */
    protected function buildJsDataLoaderOnLoaded(string $oModelJs = 'oModel') : string
    {
        return $this->buildJsDataLoaderOnLoadedViaTrait($oModelJs) . <<<JS

        {$this->buildJsDataSetter('oModel.getData()')}
        {$this->buildJsFooterRefresh('oModel.getData()', $this->buildJsJqueryElement())}

JS;
    }

    /**
     * Sends the current rows as user input `prefill` if there are unsaved changes.
     * 
     * The read action decides, whether to merge them (e.g. `ReadData` with `join_data_sheet: "[#~task:prefill#]"`).
     * Only the default server adapter is supported: it sends requests with prefill data via POST.
     * 
     * {@inheritDoc}
     * @see UI5DataElementTrait::buildJsDataLoaderParams()
     */
    protected function buildJsDataLoaderParams(string $oControlEventJsVar = 'oControlEvent', string $oParamsJs = 'params', $keepPagePosJsVar = 'bKeepPagingPos') : string
    {
        $js = $this->buildJsDataLoaderParamsViaTrait($oControlEventJsVar, $oParamsJs, $keepPagePosJsVar);
        if (! ($this->getServerAdapter() instanceof UI5FacadeServerAdapter)) {
            return $js;
        }
        return $js . $this->buildJsUserInputPrefillAdder($oParamsJs);
    }

    /**
     * Unsaved changes are kept if they are sent as `prefill` and the lazy loading action merges them
     * 
     * See `buildJsDataLoaderParams()` and `DataSpreadSheet::isUserInputKeptOnRefresh()`.
     * 
     * {@inheritDoc}
     * @see UI5JExcelTrait::isUserInputKeptOnRefresh()
     */
    protected function isUserInputKeptOnRefresh() : bool
    {
        return $this->isLazyLoading()
            && ($this->getServerAdapter() instanceof UI5FacadeServerAdapter)
            && $this->getWidget()->isUserInputKeptOnRefresh();
    }
    
    /**
     *
     * {@inheritdoc}
     * @see UI5DataElementTrait::isEditable()
     */
    protected function isEditable()
    {
        return true;
    }

    /**
     *
     * {@inheritdoc}
     * @see UI5DataElementTrait::buildJsGetRowsSelected()
     */
    protected function buildJsGetRowsSelected(string $oTableJs, bool $onlyOnCurrentPage = true): string
    {
        return '[]';
    }

    /**
     * 
     * @return string
     */
    protected function buildJsDataResetter() : string
    {
        return $this->buildJsDataResetterViaTrait() . ';' . $this->buildJsJExcelResetter();
    }
    
    /**
     * Does not restore changes from the UI5 changes model after a refresh.
     * 
     * Spreadsheet edits never reach the UI5 model - the jExcel widget tracks them itself (see
     * `buildJsEditableChangesChecker()`). The UI5 changes model only contains differences between
     * loaded rows matched by UID. For rows without a UID (e.g. template rows) these are collisions,
     * that would overwrite values merged by the server. Unsaved edits survive a refresh only if
     * the read action merges the `prefill` user input.
     * 
     * {@inheritDoc}
     * @see UI5DataElementTrait::buildJsEditableChangesApplyToModel()
     */
    protected function buildJsEditableChangesApplyToModel(string $oModelJs) : string
    {
        return '';
    }
    
    /**
     * Asks to discard changes before a refresh unless the lazy loading action merges them.
     * 
     * Spreadsheet edits are tracked by the jExcel widget and not in the UI5 changes model checked by
     * default. If the changes are sent as `prefill` and merged by the server (see `isUserInputKeptOnRefresh()`),
     * nothing is lost and no confirmation is needed.
     * 
     * {@inheritDoc}
     * @see UI5DataElementTrait::buildJsEditableChangesLostOnRefreshChecker()
     */
    protected function buildJsEditableChangesLostOnRefreshChecker() : string
    {
        if ($this->isUserInputKeptOnRefresh()) {
            return 'false';
        }
        return $this->buildJsEditableChangesChecker();
    }
    
    /**
     * @see UI5DataElementTrait::buildJsEditableChangesChecker()
     * @param string $oTableJs
     * @return string
     */
    public function buildJsEditableChangesChecker(string $oTableJs = null) : string
    {
        return "({$this->buildJsJqueryElement()}.length === 0 ? false : {$this->buildJsJqueryElement()}[0].exfWidget.hasChanges())";
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5AbstractElement::registerConditionalProperties()
     */
    public function registerConditionalProperties() : UI5AbstractElement
    {
        parent::registerConditionalProperties();
        $this->registerConditionalPropertiesOfColumns();
        $this->getController()->addOnPrefillDataChangedScript("(function(jqEl){if (jqEl.length) jqEl[0].exfWidget.refreshConditionalProperties()})({$this->buildJsJqueryElement()})");
        return $this;
    }
    
    /**
     *
     * @see UI5DataElementTrait::isWrappedInPanel()
     */
    protected function isWrappedInPanel() : bool
    {
        return true;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see JExcelTrait::buildJsDataGetter()
     */
    public function buildJsDataGetter(ActionInterface $action = null)
    {
        return <<<JS
        
        (function(){
            var bDataPending = {$this->buildJsIsDataPending()};
            if (bDataPending) {
                return {};
            }
            
            return ({$this->buildJsJExcelDataGetter($action)});
        }())
JS;
    }

    /**
     * 
     * @see \exface\Core\Facades\AbstractAjaxFacade\Elements\AbstractJqueryElement::buildJsCallFunction()
     */
    public function buildJsCallFunction(string $functionName = null, array $parameters = [], ?string $jsRequestData = null) : string
    {
        if (null !== $js = $this->buildJsCallFunctionOfJExcel($functionName, $parameters, $jsRequestData)) {
            return $js;
        }
        return $this->buildJsCallFunctionViaUI5DataDataElementTrait($functionName, $parameters, $jsRequestData);
    }
}