<?php
namespace exface\UI5Facade\Facades\Elements;

use exface\Core\Widgets\DataMatrix;
use exface\Core\Facades\AbstractAjaxFacade\Elements\JqueryDataTransposerTrait;
use exface\Core\Widgets\DataColumnTransposed;
use exface\Core\DataTypes\StringDataType;

/**
 *
 * @method DataMatrix getWidget()
 *        
 * @author Andrej Kabachnik
 *        
 */
class UI5DataMatrix extends UI5DataTable
{
    use JqueryDataTransposerTrait;
    
    protected function init()
    {
        $this->initViaTrait();
        $this->getConfiguratorElement()->setIncludeColumnsTab(false);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5DataTable::isUiTable()
     */
    public function isUiTable()
    {
        return true;    
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5DataTable::isMTable()
     */
    public function isMTable()
    {
        return false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5DataTable::buildJsConstructorForUiTable()
     */
    protected function buildJsConstructorForUiTable(string $oControllerJs = 'oController')
    {
        return parent::buildJsConstructorForUiTable($oControllerJs);
    }
    
    protected function buildJsColumnStylers() : string
    {
        $js = '';
        foreach ($this->getWidget()->getColumns() as $col) {
            $js .= $col->getCellStylerScript();
        }
        $js = trim($js);
        if ($js !== '') {
            $js = StringDataType::replacePlaceholders($js, ['table_id' => $this->getId()]);
            return <<<JS
        
        setTimeout(function(){
            $js
        }, 0);    
JS;
        }
        return '';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Elements\UI5DataTable::buildJsDataLoaderOnLoaded()
     */
    protected function buildJsDataLoaderOnLoaded(string $oModelJs = 'oModel') : string
    {
        return $this->buildJsTransposeColumns($oModelJs) . parent::buildJsDataLoaderOnLoaded($oModelJs);
    }
    
    /**
     * 
     * @param string $oModelJs
     * @return string
     */
    protected function buildJsTransposeColumns(string $oModelJs) : string
    {
        return <<<JS

(function(oModel) {        
    var oTable = sap.ui.getCore().byId('{$this->getId()}');
    var aColsNew = [];
    var oData = oModel.getData();
    
    if (! oTable._exfColModels || ! oTable._exfColControls) {
        oTable._exfColControls = oTable.getColumns();
        oTable._exfColModels = {$this->buildJsTransposerColumnModels()};
        
        // Add facade-specific column models parts
        oTable._exfColControls.forEach(function(oCol){
            var oColModel = oTable._exfColModels[oCol.data('_exfDataColumnName')];
            // Ignore system columns and placeholders - only take care of those really modeled in the UI
            if (oColModel !== undefined) {
                oColModel.oUI5Col = oCol;
            }
        });
    }
    
    var oTransposed = {$this->buildJsTranspose('oData', 'oTable._exfColModels')}
    
    oTable.removeAllColumns();
    var oColsToCopy = {};
    oTable._exfColControls.forEach(function(oColCtrl){
        var sDataColumnName = oColCtrl.data('_exfDataColumnName');
        if (sDataColumnName === undefined) return;
        var oColModel = oTable._exfColModels[sDataColumnName];
        if (oColModel === undefined) return;
        switch (true) {
            case oColModel.aReplacedWithColumnKeys.length > 0:
                var oCol = oTable._exfColControls.find(function(oCol){
                    return oCol.data('_exfDataColumnName') === oColModel.sDataColumnName;
                });
                oColModel.aReplacedWithColumnKeys.forEach(function(sColKey){
                    var oColModelNew = oTransposed.oColModelsTransposed[sColKey];
                    var oColModelToCopy = oTable._exfColModels[oColModelNew.aTransposedDataKeys[0]];
                    var oColToCopy;
                    
                    if (! (oColToCopy = oColsToCopy[oColModelToCopy.sDataColumnName])) {
                        oColToCopy = oTable._exfColControls.find(function(oCol){
                            return oCol.data('_exfDataColumnName') === oColModelToCopy.sDataColumnName;
                        });
                        oColsToCopy[oColModelToCopy.sDataColumnName] = oColToCopy;
                    } 
                    
                    // Modify all bindings replacing the original column name with the transposed one
                    var oColNew = oColToCopy.clone();
                    var oTplNew = oColToCopy.getTemplate().clone();
                    oColNew.setTemplate(oTplNew);
                    // Previously replaceAll() replaced the column name anywhere in the path, so
                    // `measure/measure` became `column_a/column_a` and `measurement` got corrupted.
                    // Now only an exact match of the leading segment is replaced, keeping the
                    // placeholder key inside the cell: `measure/measure` -> `column_a/measure`.
                    var rewritePath = function(sPath) {
                        var sOld = oColModelToCopy.sDataColumnName;
                        var sNew = oColModelNew.sDataColumnName;
                        var iStart = sPath.indexOf('>') + 1;
                        if (sPath.charAt(iStart) === '/') {
                            iStart++;
                        }
                        var sRest = sPath.slice(iStart);
                        if (sRest === sOld || sRest.startsWith(sOld + '/')) {
                            return sPath.slice(0, iStart) + sNew + sRest.slice(sOld.length);
                        }
                        return sPath;
                    };
                    // Get existing binding keys and use them to clone+modify all bindings
                    Object.keys(oTplNew.mBindingInfos).forEach(function (sProp) {
                        var oInfo = oTplNew.getBindingInfo(sProp);                    
                        var oInfoNew = {...oInfo};
                    
                        if (oInfo.parts) {
                            var aPartsNew = [];
                            oInfo.parts.forEach(function (oPart, i) {
                                oPart = {...oPart};
                                if (oPart.path) {
                                    oPart.path = rewritePath(oPart.path);
                                }
                                aPartsNew.push(oPart);
                            });
                            oInfoNew.parts = aPartsNew;
                        }
                    
                        if (oInfoNew.path) {
                            oInfoNew.path = rewritePath(oInfoNew.path);
                        }
                    
                        oTplNew.bindProperty(sProp, oInfoNew);
                    });

                    oColNew.getLabel()
                        .setText(oColModelNew.sCaption)
                        .setTooltip(oColModelNew.sHint);
                    oColNew.data('_exfCaption', oColModelNew.sCaption);
                    oColNew.data('_exfAbbreviation', oColModelNew.sCaption);
                    oColNew.setSorted(false);
                    oColNew.setShowSortMenuEntry(false);
                    oColNew.setShowFilterMenuEntry(false);
                    oColNew.setVisible(! oColModelNew.bHidden);
                    
                    oTable.addColumn(oColNew);
                });
                break;
            case oColModel.bTransposeData === true:
                break;
            default:
                oTable.addColumn(oColCtrl);
                break;
        }
    });
    
    oModel.setData(oTransposed.oDataTransposed);

})($oModelJs);

JS;
    }

    /**
     * Determines whether or not the transposed values, including labels, will be formatted or raw. Default is false for UI5
     * @return bool
     */
    protected function willFormatValuesOnTranspose() : bool
    {
        return $this->getWidget()->getFormatValuesOnTranspose(false);
    }
}