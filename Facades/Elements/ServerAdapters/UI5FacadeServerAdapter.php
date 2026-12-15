<?php
namespace exface\UI5Facade\Facades\Elements\ServerAdapters;

use exface\Core\Interfaces\Widgets\iUseInputWidget;
use exface\UI5Facade\Facades\Elements\UI5AbstractElement;
use exface\UI5Facade\Facades\Interfaces\UI5ServerAdapterInterface;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Actions\ReadData;
use exface\Core\Actions\ReadPrefill;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Widgets\Button;
use exface\Core\DataTypes\OfflineStrategyDataType;
use exface\UI5Facade\Facades\Elements\UI5Button;
use exface\Core\Interfaces\Actions\iCreateData;
use exface\Core\Interfaces\Actions\iUpdateData;
use exface\Core\Actions\CopyData;
use exface\Core\Interfaces\Actions\iDeleteData;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;

class UI5FacadeServerAdapter implements UI5ServerAdapterInterface
{
    const OFFLINE_DATA_EFFECT_CREATE = 'create';
    const OFFLINE_DATA_EFFECT_UPDATE = 'update';
    const OFFLINE_DATA_EFFECT_COPY = 'copy';
    const OFFLINE_DATA_EFFECT_DELETE = 'delete';
    const OFFLINE_DATA_EFFECT_NONE = 'none';
    
    private $element = null;
    
    public function __construct(UI5AbstractElement $element)
    {
        $this->element = $element;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Interfaces\UI5ServerAdapterInterface::getElement()
     */
    public function getElement() : UI5AbstractElement
    {
        return $this->element;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\UI5Facade\Facades\Interfaces\UI5ServerAdapterInterface::buildJsServerRequest()
     */
    public function buildJsServerRequest(ActionInterface $action, string $oModelJs, string $oParamsJs, string $onModelLoadedJs, string $onErrorJs = '', string $onOfflineJs = '', string $fnUploadProgressJs = '') : string
    {
        switch (true) {
            case $action instanceof ReadPrefill:
                return $this->buildJsPrefillLoader($oModelJs, $oParamsJs, $onModelLoadedJs, $onErrorJs, $onOfflineJs);
            case $action instanceof ReadData:
                return $this->buildJsDataLoader($oModelJs, $oParamsJs, $onModelLoadedJs, $onErrorJs, $onOfflineJs);
            default:
                return $this->buildJsClickCallServerAction($action, $oModelJs, $oParamsJs, $onModelLoadedJs, $onErrorJs, $onOfflineJs, $fnUploadProgressJs);
        }
    }
    
    /**
     * 
     * @param ActionInterface $action
     * @param MetaObjectInterface $prevLevelObject
     * @param string $prevLevelName
     * @return array
     */
    protected function getEffectedRelations(ActionInterface $action, MetaObjectInterface $prevLevelObject = null, string $prevLevelName = null) : array
    {
        $effects = [];
        $button = $action->isDefinedInWidget() ? $action->getWidgetDefinedIn() : null;
        if ($button) {
            if (! ($name = $button->getCaption())) {
                $name = $action->getName();
            }
            $thisLevelObject = $button->getMetaObject();
            
            if ($thisLevelObject !== $prevLevelObject) {
                if ($prevLevelName && $prevLevelObject && $prevLevelObject !== $button->getMetaObject()) {
                    $name .= ' > ' . $prevLevelName;
                }
                if ($prevLevelObject !== null && $relationFromPrev = $prevLevelObject->findRelation($thisLevelObject, true)) {
                    $effects[] = [
                        'name' => $name,
                        'relation' => $relationFromPrev
                    ];
                }
            }
            /*
             if ($action->getMetaObject() !== $button->getMetaObject() && $action->getMetaObject() !== $prevLevelObject) {
             $thisLevelObject = $action->getMetaObject();
             $effects[] = [
             'object_alias' => $thisLevelObject->getAliasWithNamespace(),
             'object_uid' => $thisLevelObject->getId(),
             'name' => $name
             ];
             }*/
            
            if (($button instanceof iUseInputWidget) && $inputWidget = $button->getInputWidget()) {
                if ($inputWidget->getMetaObject() !== $button->getMetaObject() && $inputWidget->getMetaObject() !== $prevLevelObject && $relationFromPrev = $prevLevelObject->findRelation($inputWidget->getMetaObject(), true)) {
                    $effects[] = [
                        'name' => $name,
                        'relation' => $relationFromPrev
                    ];
                }
                if ($inputDialogTrigger = $inputWidget->getParentByClass(Button::class)) {
                    if ($parentAction = $inputDialogTrigger->getAction()) {
                        $effects = array_merge($effects, $this->getEffectedRelations($parentAction, $thisLevelObject, $name));
                    }
                }
            }
        }
        
        return $effects;
    }
    
    /**
     * 
     * @param ActionInterface $action
     * @param string $oRequestParamsJs
     * @param string $aEffectsJs
     * @return string
     */
    protected function buildJsEffects(ActionInterface $action, string $oRequestParamsJs, string $aEffectsJs) : string
    {
        $triggerEl = $this->getElement();
        $thisObj = $triggerEl->getMetaObject();
        $selfEffectName = json_encode($triggerEl->getWidget()->getCaption());
        if ($triggerEl instanceof UI5Button) {
            $eventParamsJs = $triggerEl->buildJsTriggerActionEffects($action, true);
        } else {
            $eventParamsJs = '[]';
        }
        $effectsJs .= <<<JS
        
                            $aEffectsJs.push({
                                name: {$selfEffectName},
                                effected_object_alias: "{$thisObj->getAliasWithNamespace()}",
                                effected_object_uid: "{$thisObj->getId()}",
                                effected_object_key_alias: "{$thisObj->getUidAttributeAlias()}",
                                key_column: "{$thisObj->getUidAttributeAlias()}",
                                key_values: function(){
                                    return ({$oRequestParamsJs}.data.rows || []).map(function(row,index) {
                                        return row['{$thisObj->getUidAttributeAlias()}'];
                                    })
                                }(),
                                event_params: $eventParamsJs
                            });
JS;
        foreach ($this->getEffectedRelations($action, $thisObj) as $effect) {
            $effectedRel = $effect['relation'];
            $effectedObj = $effectedRel->getRightObject();
            $effectedKeyDataCol = $effectedRel->getLeftKeyAttribute()->getAlias();
            $effectsJs .= <<<JS
            
                            $aEffectsJs.push({
                                name: "{$effect['name']}",
                                effected_object_alias: "{$effectedObj->getAliasWithNamespace()}",
                                effected_object_uid: "{$effectedObj->getId()}",
                                effected_object_key_alias: "{$effectedRel->getRightKeyAttribute()->getAlias()}",
                                key_column: "{$effectedKeyDataCol}",
                                key_values: function(){
                                    return ({$oRequestParamsJs}.data.rows || []).map(function(row,index) {
                                        return row['{$effectedKeyDataCol}'];
                                    })
                                }()
                            });
JS;
        }
        
        return $effectsJs;
    }
    
    /**
     * Builds the action request, optionally reporting progress on its online XHR.
     */
    protected function buildJsClickCallServerAction(ActionInterface $action, string $oModelJs, string $oParamsJs, string $onModelLoadedJs, string $onErrorJs = '', string $onOfflineJs = '', string $fnUploadProgressJs = '') : string
    {
        $headers = ! empty($this->getElement()->getAjaxHeaders()) ? 'headers: ' . json_encode($this->getElement()->getAjaxHeaders()) . ',' : '';
        $xhrJs = $fnUploadProgressJs === '' ? '' : <<<JS
                                    xhr: function() {
                                        const oXhr = $.ajaxSettings.xhr();
                                        oXhr.upload?.addEventListener('progress', {$fnUploadProgressJs});
                                        return oXhr;
                                    },
JS;
        $method = $this->getElement()->getFacade()->getConfig()->getOption('FACADE.AJAX.DEFAULT.METHOD');
        $controller = $this->getElement()->getController();
        
        $actionName = $this->getElement()->getWidget()->getCaption();
        if ($actionName === null || $actionName === '') {
            $actionName = $action->getName();
        }
        $actionNameJs = json_encode($actionName);
        $objectNameJs = json_encode($action->getMetaObject()->getName());
        $skipOfflineJs = $action->getOfflineStrategy() === OfflineStrategyDataType::SKIP ? 'true' : 'false';
        
        $coreTranslator = $this->getElement()->getWorkbench()->getCoreApp()->getTranslator();
        
        return <<<JS

                            var bSkipIfOffline = $skipOfflineJs;
                            var response;
                            var aEffects = [];
                            var fnOnModelLoaded = function() {
                                $onModelLoadedJs
                            };
                            var fnOnOffline = function() {
                                {$onOfflineJs}
                            };
                            var fnOnError = function() {
                                {$onErrorJs}
                            };

                            {$this->buildJsEffects($action, $oParamsJs, 'aEffects')};

							$oParamsJs.webapp = '{$this->getElement()->getFacade()->getWebapp()->getRootPage()->getAliasWithNamespace()}';
                            var oComponent = {$controller->buildJsComponentGetter()};                
                            if (!exfLauncher.isOnline()) {
                                if (bSkipIfOffline) {
                                    fnOnModelLoaded();
                                    return $oModelJs;
                                }
                                if (exfPWA) {
                                    var actionParams = {
                                        type: '{$method}',
        								url: '{$this->getElement()->getAjaxUrl()}',
                                        {$headers}
        								data: {$oParamsJs}
                                    };                          
                                    exfPWA.actionQueue.add(
                                        actionParams, 
                                        '{$action->getMetaObject()->getAliasWithNamespace()}',
                                        {$actionNameJs},
                                        {$objectNameJs},
                                        aEffects,
                                        '{$this->getOfflineDataEffect($action)}',
                                        ! exfLauncher.isOfflineVirtually(),                               
                                    )
                                    .then(function(key) {
                                        response = {success: '{$coreTranslator->translate('OFFLINE.ACTIONS.ACTION_QUEUED')}'};
                                        $oModelJs.setData(response);
                                        fnOnModelLoaded();
                                    })
                                    .catch(function(error) {
                                        console.error(error);
                                        response = {error: '{$coreTranslator->translate('OFFLINE.ACTIONS.ACTION_QUEUE_FAILED')}'}
                                        {$this->getElement()->buildJsShowMessageError('response.error', '"Server error"')}
                                        fnOnError();
                                    })
                                    oComponent.getPWA().updateQueueCount();
                                } else {
                                    fnOnOffline();
                                }
                                return $oModelJs;
                            } else {
                                return $.ajax({
    								type: '{$method}',
    								url: '{$this->getElement()->getAjaxUrl()}',
                                    {$headers}
                                    {$xhrJs}
    								data: $oParamsJs,
    								success: function(data, textStatus, jqXHR) {
                                        if (typeof data === 'object') {
                                            response = data;
                                        } else {
                                            response = {};
        									try {
        										response = $.parseJSON(data);
        									} catch (e) {
        										response.error = data;
        									}
                                        }
    				                   	if (response.success !== undefined) {
                                            $oModelJs.setData(response);
    										fnOnModelLoaded();
    				                    } else {
    										{$this->getElement()->buildJsShowMessageError('response.error', '"Server error"')}
                                            console.log('AJAX error');
                                            fnOnError();
    				                    }
    								},
    								error: function(jqXHR, textStatus, errorThrown){
                                        fnOnError();
                                        if (!exfLauncher.isOnline()) {
                                            fnOnOffline();
                                        } else {
                                            {$this->getElement()->getController()->buildJsComponentGetter()}.showAjaxErrorDialog(jqXHR)
                                        }
    								}
    							})
                                .then(function(){
                                    return $oModelJs;
                                });
                            }
                                        
JS;
    }
    
    protected function getOfflineDataEffect(ActionInterface $action) : string
    {
        switch (true) {
            case $action instanceof CopyData:
                $offlineDataEffect = self::OFFLINE_DATA_EFFECT_COPY;
                break;
            case $action instanceof iCreateData:
                $offlineDataEffect = self::OFFLINE_DATA_EFFECT_CREATE;
                break;
            case $action instanceof iUpdateData:
                $offlineDataEffect = self::OFFLINE_DATA_EFFECT_UPDATE;
                break;
            case $action instanceof iDeleteData:
                $offlineDataEffect = self::OFFLINE_DATA_EFFECT_DELETE;
                break;
            default:
                $offlineDataEffect = self::OFFLINE_DATA_EFFECT_NONE;
                break;
        }
        
        return $offlineDataEffect;
    }
    
    /**
     * Builds the JS for the read request of the server adapter.
     * 
     * Sends the request as POST if the params contain a serialized spreadsheet `prefill`: it can be too large for a URL.
     * 
     * @param string $oModelJs
     * @param string $oParamsJs
     * @param string $onModelLoadedJs
     * @param string $onErrorJs
     * @param string $onOfflineJs
     * @return string
     */
    protected function buildJsDataLoader(string $oModelJs, string $oParamsJs, string $onModelLoadedJs, string $onErrorJs = '', string $onOfflineJs = '') : string
    {
        $headers = ! empty($this->getElement()->getAjaxHeaders()) ? 'headers: ' . json_encode($this->getElement()->getAjaxHeaders()) . ',' : '';
        $method = $this->getElement()->getFacade()->getConfig()->getOption('FACADE.AJAX.READ.METHOD');
        $prefillParam = AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA;
        return <<<JS
                
                $oParamsJs.webapp = '{$this->getElement()->getFacade()->getWebapp()->getRootPage()->getAliasWithNamespace()}';                

                return $.ajax({
					type: typeof {$oParamsJs}.{$prefillParam} === 'string' ? 'POST' : '{$method}',
					url: '{$this->getElement()->getAjaxUrl()}',
                    {$headers}
					data: {$oParamsJs},
					success: function(data, textStatus, jqXHR) {
                        if (typeof data === 'object') {
                            response = data;
                        } else {
                            var response = {};
							try {
								response = $.parseJSON(data);
							} catch (e) {
								response.error = data;
							}
                        }
	                   	if (response.success !== undefined) {
                            $oModelJs.setData(response);
							{$onModelLoadedJs}
	                    } else {
							if (!exfLauncher.isOnline()) {
                                if (oData.length = 0) {
                                    {$onOfflineJs}
                                } else {
                                    {$this->getElement()->getController()->buildJsComponentGetter()}.showDialog('{$this->getElement()->translate('WIDGET.DATATABLE.OFFLINE_ERROR')}', '{$this->getElement()->translate('WIDGET.DATATABLE.OFFLINE_ERROR_TITLE')}', 'Error');
                                }
                            } else {
                                {$this->getElement()->buildJsShowError('jqXHR.responseText', "(jqXHR.statusCode+' '+jqXHR.statusText)")}
                            }
                            {$onErrorJs}
	                    }
					},
					error: function(jqXHR, textStatus, errorThrown){
                        {$onErrorJs}
                        if (!exfLauncher.isOnline()) {
                            {$onOfflineJs}
                        } else {
                            {$this->getElement()->getController()->buildJsComponentGetter()}.showAjaxErrorDialog(jqXHR)
                        }
					}
				})
                .then(function(){
                    return $oModelJs;
                });
                
JS;
    }
    
    protected function buildJsPrefillLoader(string $oModelJs, string $oParamsJs, string $onModelLoadedJs, string $onErrorJs = '', string $onOfflineJs = '') : string
    {
        $headers = $this->getElement()->getAjaxHeaders();
        $headers['X-Offline-Strategy'] = 'NetworkFirst';
        $headersJs = 'headers: ' .  json_encode($headers) . ',';
        $method = $this->getElement()->getFacade()->getConfig()->getOption('FACADE.AJAX.PREFILL.METHOD');
        return <<<JS
        
            $oParamsJs.webapp = '{$this->getElement()->getFacade()->getWebapp()->getRootPage()->getAliasWithNamespace()}';                
            
            return $.ajax({
                url: "{$this->getElement()->getAjaxUrl()}",
                type: "{$method}",
				data: {$oParamsJs},
                {$headersJs}
                success: function(response, textStatus, jqXHR) {
                    var oPrefillRow = {};
                    if (Object.keys({$oModelJs}.getData()).length !== 0) {
                        {$oModelJs}.setData({});
                    }
                    if (Array.isArray(response.rows) && response.rows.length > 0) {
                        if (response.rows.length > 1) {
                            console.warn("Ambiguos view prefill: received " + response.rows.length + " rows instead of 0 or 1! Only the first data row is visible.");
                            response.rows.forEach(function(oRow) {
                                for (var sCol in oRow) {
                                    switch (true) {
                                        case oPrefillRow[sCol] == oRow[sCol]:
                                            break;
                                        case oPrefillRow[sCol] === undefined || oPrefillRow[sCol] === '':
                                            oPrefillRow[sCol] = oRow[sCol];
                                            break;
                                        default: 
                                            oPrefillRow[sCol] += ',' + oRow[sCol];
                                    }
                                }
                            });
                            
                        } else {
                            oPrefillRow = response.rows[0];
                        }

                        {$oModelJs}.setData(oPrefillRow);
                    }
                    {$onModelLoadedJs}
                },
                error: function(jqXHR, textStatus, errorThrown){
                    {$onErrorJs}
                    if (!exfLauncher.isOnline()) {
                        {$onOfflineJs}
                    } else {
                        {$this->getElement()->getController()->buildJsComponentGetter()}.showAjaxErrorDialog(jqXHR)
                    }
                }
			})
            .then(function(){
                return $oModelJs;
            })
JS;
    }
}