<?php
namespace exface\UI5Facade\Facades;

use exface\Core\CommonLogic\Debugger;
use exface\Core\Contexts\DebugContext;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Facades\FacadeRoutingError;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsListFormatter;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsStringFormatter;
use exface\Core\Facades\AbstractAjaxFacade\Tours\DriverJsTourDriver;
use exface\Core\Facades\AbstractHttpFacade\FacadeResolver;
use exface\Core\Facades\AbstractHttpFacade\Middleware\ServerTimingMiddleware;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsDateFormatter;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsTimeFormatter;
use exface\Core\Interfaces\Facades\TourableFacadeInterface;
use exface\Core\Interfaces\Selectors\AliasSelectorInterface;
use exface\Core\Interfaces\Tours\TourDriverInterface;
use exface\UI5Facade\Facades\Formatters\UI5DateFormatter;
use exface\UI5Facade\Facades\Formatters\UI5DefaultFormatter;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsBooleanFormatter;
use exface\UI5Facade\Facades\Formatters\UI5BooleanFormatter;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsNumberFormatter;
use exface\UI5Facade\Facades\Formatters\UI5ListFormatter;
use exface\UI5Facade\Facades\Formatters\UI5NumberFormatter;
use exface\UI5Facade\Facades\Formatters\UI5StringFormatter;
use exface\UI5Facade\Facades\Middleware\UI5TableUrlParamsReader;
use exface\UI5Facade\Facades\Middleware\UI5WebappRouter;
use exface\UI5Facade\Webapp;
use exface\Core\Interfaces\WidgetInterface;
use exface\UI5Facade\Facades\Elements\UI5AbstractElement;
use exface\Core\Interfaces\Model\UiPageInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use exface\UI5Facade\Facades\Interfaces\UI5ControllerInterface;
use exface\UI5Facade\UI5Controller;
use exface\Core\Exceptions\LogicException;
use exface\UI5Facade\Facades\Interfaces\UI5ViewInterface;
use exface\UI5Facade\UI5View;
use exface\Core\Facades\AbstractAjaxFacade\Formatters\JsEnumFormatter;
use exface\UI5Facade\Facades\Formatters\UI5EnumFormatter;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\UI5Facade\Facades\Formatters\UI5TimeFormatter;
use exface\Core\Interfaces\Exceptions\ErrorExceptionInterface;
use exface\Core\Exceptions\Facades\FacadeLogicError;
use GuzzleHttp\Psr7\Response;
use exface\UI5Facade\Facades\Templates\UI5CustomPlaceholders;
use exface\Core\Facades\AbstractAjaxFacade\Templates\FacadePageTemplateRenderer;
use exface\Core\Interfaces\Selectors\FacadeSelectorInterface;
use exface\Core\Interfaces\PWA\PWAInterface;
use exface\Core\Interfaces\Selectors\PWASelectorInterface;
use exface\Core\CommonLogic\Selectors\PWASelector;
use exface\Core\Interfaces\Exceptions\AuthorizationExceptionInterface;
use exface\Core\Interfaces\Facades\PWAFacadeInterface;
use Psr\Http\Message\UriInterface;
use exface\Core\Widgets\PivotTable;
use exface\UI5Facade\Facades\Elements\UI5PerspectivePivotTable;

/**
 * Renders SAP Fiori apps using OpenUI5 or SAP UI5.
 * 
 * ## Page templates
 * 
 * As suggested by the Fiori guidelines, the UI can be rendered spacier or more condencend to make it
 * better suitable for different screen sizes. This can be controlled by setting the `content_density`
 * property of the page template.
 * 
 * ### Template files and placeholders
 * 
 * This facade uses *.html files as templates (to be placed in `page_template_file_path`). Along with
 * regula HTML and JavaScript these templates can contain the following placeholders
 * 
 * - `[#~head#]` - replaced by the output of `Facade::buildHtmlHead($widget, true)`
 * - `[#~body#]` - replaced by the output of `Facade::buildHtmlBody($widget)`
 * - `[#~widget:<widget_type>#] - renders a widget, e.g. `[#~widget:NavCrumbs#]`
 * - `[#~url:<page_selector>#]` - replaced by the URL to the page identified by the 
 * `<page_selector>` (i.e. UID or alias with namespace) or to the server adress
 * - `[#~page:<attribute_alias|url>#]` - replaced by the value of a current page's attribute or URL
 * - `[#~config:<app_alias>:<config_key>#]` - replaced by the value of the configuration option
 * - `[#~translate:<app_alias>:<message>#]` - replaced by the message's translation to current locale
 * - `[#~session:<option>#]` - replaced by session option values
 * - `[#~facade:<property>]` - replaced by the value of a current facade's attribute
 * - `[#ui5:density_body_class#]` - replaced by CSS classes for the `<body>` tag
 * 
 * ## Custom facade options for widgets
 * 
 * ### `Button` and derivatives
 * 
 * - `custom_request_data_script` [string] - allows to process the javascript variable `requestData`
 * right before the action is actually performed. Returning FALSE will prevent the the action!
 * 
 * ### `Input` and derivatives
 * 
 * - `advance_focus_on_enter` [boolean] - makes the focus go to the next focusable widget when ENTER 
 * is pressed (in addition to the default TAB).
 * 
 * @method ui5AbstractElement getElement($widget)
 * 
 * @author Andrej Kabachnik
 *
 */
class UI5Facade extends AbstractAjaxFacade implements PWAFacadeInterface, TourableFacadeInterface
{
    private $webapp = null;
    
    private $contentDensity = null;
    
    private $theme = null;
    
    private $themeHeaderColor = null;
    
    private $themeHeaderTextColor = null;
    
    private TourDriverInterface $tourDriver;
    
    /**
     * Cache for config key WIDGET.DIALOG.MAXIMIZE_BY_DEFAULT_IN_ACTIONS:
     * @var array [ action_alias => true/false ]
     */
    private $config_maximize_dialog_on_actions = [];
    
    public function __construct(FacadeSelectorInterface $selector)
    {
        parent::__construct($selector);
        $this->setClassPrefix('UI5');
        $this->setClassNamespace(__NAMESPACE__);
        $this->tourDriver = new DriverJsTourDriver($this);
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::getElementClassForWidget()
     */
    protected function getElementClassForWidget(WidgetInterface $widget) : string
    {
        /* TODO #perspective-pivottable remove PivotTable.js integration once perspective covers all use-cases */
        if ($widget instanceof PivotTable && strcasecmp((string) $this->getConfig()->getOption('WIDGET.PIVOTTABLE.RENDERER'), 'Perspective') === 0) {
            return UI5PerspectivePivotTable::class;
        }
        return parent::getElementClassForWidget($widget);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::handle()
     */
    public function handle(ServerRequestInterface $request) : ResponseInterface
    {
        /* @var $task \exface\Core\CommonLogic\Tasks\HttpTask */
        if ($task = $request->getAttribute($this->getRequestAttributeForTask())) {
            $appRootPageAlias = null;
            if ($this->webapp === null) {
                if (! $appRootPageAlias = $task->getParameter('webapp')) {
                    if ($task->isTriggeredOnPage()) {
                        $appRootPageAlias = $task->getPageSelector()->__toString();
                    }
                } 
                if ($appRootPageAlias) {
                    $this->initWebapp($appRootPageAlias);
                } else {
                    throw new FacadeLogicError('Cannot determine webapp from request!');
                }
            }
        }
        return parent::handle($request);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::createResponseFromError()
     */
    public function createResponseFromError(\Throwable $exception, ServerRequestInterface $request = null, UiPageInterface $page = null) : ResponseInterface 
    {
        // We need a webapp to create an error UI, so we must init one here if it's not there already!
        if ($this->webapp === null) {
            if ($page !== null) {
                $rootPageAlias = $page->getAliasWithNamespace();
            } else {
                $rootPageAlias = $this->getWorkbench()->getConfig()->getOption('SERVER.INDEX_PAGE_SELECTOR');
            }
            $this->initWebapp($rootPageAlias);
        }
        return parent::createResponseFromError($exception, $request, $page);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildHtmlBody()
     */
    public function buildHtmlBody(WidgetInterface $widget)
    {
        return $this->buildJs($widget);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildHtml($widget)
     */
    public function buildHtml(WidgetInterface $widget)
    {
        $element = $this->getElement($widget);
        return $element->buildJsConstructor();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildJs()
     */
    public function buildJs(\exface\Core\Widgets\AbstractWidget $widget)
    {
        $element = $this->getElement($widget);
        $webapp = $this->getWebapp();
        $controller = $this->createController($element);
        
        if ($widget !== $webapp->getRootPage()->getWidgetRoot()) {
            return <<<JS
    
    {$controller->buildJsController()}
    
    {$controller->getView()->buildJsView()}

JS;
        }
    }
    
    /**
     * Returns TRUE if a dialog generated by the given action should be maximized by default
     * according to the current facade configuration - and FALSE otherwise.
     * 
     * @param ActionInterface $action
     * @return boolean
     */
    public function getConfigMaximizeDialogByDefault(ActionInterface $action)
    {
        // Check the cache first.
        if (array_key_exists($action->getAliasWithNamespace(), $this->config_maximize_dialog_on_actions)) {
            return $this->config_maximize_dialog_on_actions[$action->getAliasWithNamespace()];
        }
        
        // If no cache hit, see if the action matches one of the action selectors from the config or
        // is derived from them. If so, return TRUE and cache the result to avoid having to do the
        // checks again for the next button with the same action. This saves a lot of checks as
        // generic actions like ShowObjectEditDialog are often used for multiple buttons.
        $selectors = $this->getConfig()->getOption('WIDGET.DIALOG.MAXIMIZE_BY_DEFAULT_IN_ACTIONS');
        if ($selectors instanceof UxonObject) {
            foreach ($selectors as $selector) {
                if ($action->is($selector)) {
                    $this->config_maximize_dialog_on_actions[$action->getAliasWithNamespace()] = true;
                    return true;
                }
            }
        }
        
        // Cache FALSE results too.
        $this->config_maximize_dialog_on_actions[$action->getAliasWithNamespace()] = false;
        return false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::getDataTypeFormatter()
     */
    public function getDataTypeFormatterForUI5Bindings(DataTypeInterface $dataType)
    {
        $formatter = $this->getDataTypeFormatter($dataType);
        
        switch (true) {
            case $formatter instanceof JsListFormatter:
                return new UI5ListFormatter($formatter);
            case $formatter instanceof JsBooleanFormatter:
                return new UI5BooleanFormatter($formatter);
            case ($formatter instanceof JsNumberFormatter) && $formatter->getDataType()->getBase() === 10:
                return new UI5NumberFormatter($formatter);
            case ($formatter instanceof JsTimeFormatter):
                return new UI5TimeFormatter($formatter);
            case $formatter instanceof JsDateFormatter:
                return new UI5DateFormatter($formatter);
            case $formatter instanceof JsEnumFormatter:
                return new UI5EnumFormatter($formatter);
            case $formatter instanceof JsStringFormatter:
                return new UI5StringFormatter($formatter);
        }
        
        return new UI5DefaultFormatter($formatter);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Facades\HttpFacadeInterface::getUrlRoutePatterns()
     */
    public function getUrlRoutePatterns() : array
    {
        return [
            "/[\?&]tpl=ui5/",
            "/\/api\/ui5[\/?]/"
        ];
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::getMiddleware()
     */
    protected function getMiddleware() : array
    {
        $middleware = parent::getMiddleware();
        array_unshift($middleware, new ServerTimingMiddleware($this));
        $middleware[] = new UI5TableUrlParamsReader($this, 'getInputData', 'setInputData');
        $middleware[] = new UI5WebappRouter($this);
        
        return $middleware;
    }
    
    /**
     * 
     * @return string
     */
    public function getWebappFacadeFolder() : string
    {
        return $this->getApp()->getDirectoryAbsolutePath() . DIRECTORY_SEPARATOR . 'Facades' . DIRECTORY_SEPARATOR . 'Webapp' . DIRECTORY_SEPARATOR;
    }
    
    public function getWebapp() : Webapp
    {
        return $this->webapp;
    }
    
    /**
     * 
     * @param string $id
     * @return Webapp
     */
    public function initWebapp(string $id, array $config = null) : Webapp
    {
        if ($this->webapp !== null) {
            throw new LogicException('Cannot initialize webapp in "' . $this->getAlias() . '": it had been already initialized previously!');
        }
        $config = $config === null ? $this->getWebappDefaultConfig($id) : $config;
        $app = new Webapp($this, $id, $this->getWebappFacadeFolder(), $config);
        $this->webapp = $app;
        return $app;
    }
    
    protected function getWebappDefaultConfig(string $appId) : array
    {
        $config = $this->getConfig();
        return [
            'app_id' => $appId,
            'component_path' => str_replace('.', '/', $appId),
            //'name' => 'axenox WMS MDE', 
            //'current_version' => '1.0.0', 
            //'current_version_date' => '2018-04-25 14:10:40',
            //'app_title' => '{{appTitle}}', 
            'ui5_min_version' => '1.52', 
            //'root_page_alias' => 'axenox.wms.mde-verladen-x', 
            'root_url' => '/exface',
            //'ui5_source' => 'https://openui5.hana.ondemand.com/resources/sap-ui-core.js', 
            //'ui5_theme' => 'sap_belize', 
            'ui5_app_control' => 'sap.m.App',
            //'app_subTitle' => '', 
            //'app_shortTitle' => '', 
            //'app_info' => '', 
            //'app_description' => '{{appDescription}}', 
            'assets_path' => $this->buildUrlToFacade(true) . '/webapps/' . $appId,
            'pwa_flag' => $config->getOption('PWA.ENABLED'),
            'pwa_theme_color' => $config->getOption('PWA.DEFAULT_STYLE.THEME_COLOR'),
            'pwa_background_color' => $config->getOption('PWA.DEFAULT_STYLE.BACKGROUND_COLOR'),
            'use_combined_viewcontrollers' => $config->getOption('UI5.USE_COMBINED_VIEWCONTROLLERS')
        ];
    }
    
    /**
     * 
     * @param UI5AbstractElement $element
     * @param string $controllerName
     * @return UI5ControllerInterface
     */
    public function createController(UI5AbstractElement $element, $controllerName = null) : UI5ControllerInterface
    {
        if ($controllerName === null) {
            $controllerName = $this->getWebapp()->getControllerName($element->getWidget());
        }
        $controller = new UI5Controller($this->getWebapp(), $controllerName, $this->createView($element));
        $element->setController($controller);
        
        $controller->addExternalCss($this->buildUrlToSource('LIBS.FACADE.CSS'));
        $controller->addExternalCss($this->buildUrlToSource('LIBS.FONT_AWESOME.CSS'));
        
        $controller->addExternalModule('libs.font_awesome.plugin', $this->buildUrlToSource('LIBS.FONT_AWESOME.PLUGIN'));
        $controller->addExternalModule('libs.exface.custom_controls', $this->buildUrlToSource('LIBS.FACADE.CUSTOM_CONTROLS'));
        
        UI5DateFormatter::registerMoment($this, $controller);
        // Include our main toolbax exfTools
        $controller->addExternalModule('libs.exface.exfTools', $this->buildUrlToSource("LIBS.EXFTOOLS.JS"), null, 'exfTools');
        
        // Include the setup manager library, in order to use exfSetupManager in CallWidgetFunction actions
        $controller->addExternalModule('exface.openui5.exfSetupManager', $this->buildUrlToSource("LIBS.SETUPMANAGER.JS"), null, 'exfSetupManager');
        $controller->addOnInitScript('exfSetupManager.init?.(' . $element->escapeString($this->getWorkbench()->getInstallationName()) . ');');

        // Include the layout logic of sap.ui.table.Table (column widths, wrapping row heights, scrolling)
        $controller->addExternalModule('exface.openui5.exfTableLayout', $this->buildUrlToSource("LIBS.TABLELAYOUT.JS"), null, 'exfTableLayout');

        if ($this->getWorkbench()->getContext()->getScopeWindow()->hasContext(DebugContext::class)) {
            $controller->addExternalModule('libs.exface.exfDebugger', $this->buildUrlToSource('LIBS.EXFDEBUGGER.JS'), null, 'exfDebugger');
        }
        
        return $controller;
    }
    
    /**
     * 
     * @param UI5AbstractElement $element
     * @param string $viewName
     * @return UI5ViewInterface
     */
    public function createView(UI5AbstractElement $element, $viewName = null) : UI5ViewInterface
    {
        $widget = $element->getWidget();
        if ($viewName === null) {
            $viewName = $this->getWebapp()->getViewName($widget);
        }
        return new UI5View($this->getWebapp(), $viewName, $element);
    }
    
    public function getUI5LibrariesUsed() : array
    {
        return [
            'sap.m',
            'sap.tnt',
            'sap.ui.unified',
            'sap.ui.commons',
            'sap.ui.table',
            'sap.f',
            'sap.uxap'
        ];
    }
    
    /**
     * Returns the absolute path to the UI5 sources ending with a directory separator.
     * 
     * E.g. C:\wamp\www\exface\exface\vendor\exface\UI5Facade\facades\js_openui5\
     * 
     * @return string
     */
    public function getUI5LibrariesPath() : string
    {
        return $this->getApp()->getDirectoryAbsolutePath() . DIRECTORY_SEPARATOR . 'Facades' . DIRECTORY_SEPARATOR . 'js_openui5' . DIRECTORY_SEPARATOR;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildHtmlHeadCommonIncludes()
     */
    public function buildHtmlHeadCommonIncludes() : array
    {
        $tags = $this->buildHtmlHeadIcons();
        $webapp = $this->getWebapp();
        $tags[] = '<link rel="manifest" href="' . $webapp->getComponentUrl() . 'manifest.json">';        
        return $tags;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildResponseData()
     */   
    public function buildResponseData(DataSheetInterface $data_sheet, WidgetInterface $widget = null)
    {
        $data = [];
        $data['oId'] = $data_sheet->getMetaObject()->getId();
        $data['rows'] = array_merge($this->buildResponseDataRowsSanitized($data_sheet, true, false), $data_sheet->getTotalsRows());
        $data['recordsFiltered'] = $data_sheet->countRowsInDataSource();
        $data['recordsTotal'] = $data_sheet->countRowsInDataSource();
        if (! is_null($data_sheet->getRowsLimit())) {
            $data['recordsLimit'] = $data_sheet->getRowsLimit();
            $data['recordsOffset'] = $data_sheet->getRowsOffset();
        }
        
        $data['footerRows'] = count($data_sheet->getTotalsRows());
        return $data;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildResponseDataError($exception)
     */
    public function buildResponseDataError(\Throwable $exception, bool $forceHtmlEntities = false)
    {
        $data = parent::buildResponseDataError($exception, $forceHtmlEntities);
        if ($this->isShowingErrorMessage($exception)) {
            $data['error']['message'] = $forceHtmlEntities ? htmlspecialchars($exception->getMessage()) : $exception->getMessage();
        }
        return $data;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildHtmlFromError()
     */
    protected function buildHtmlFromError(\Throwable $exception, ServerRequestInterface $request = null, UiPageInterface $page = null) : string
    {
        // Only show exception messages to users, that normally would see error details
        // Ask the parent for error details as the UI5Facade does not have a real detail
        // mode.
        if (parent::isShowingErrorDetails() === false) {
            return '';
        }
        if ($request !== null && $this->isRequestFrontend($request)) {
            return Debugger::printExceptionAsHtml($exception);
        } else {
            return htmlspecialchars($exception->getMessage());
        }
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::isShowingErrorDetails()
     */
    public function isShowingErrorDetails() : bool
    {
        return false;
    }
    
    /**
     * Returns TRUE if error detail widgets are to be shown.
     *
     * @return bool
     */
    public function isShowingErrorMessage(\Throwable $e) : bool
    {
        return parent::isShowingErrorDetails();
    }
    
    /**
     *
     * @return string
     */
    public function getContentDensity() : string
    {
        return $this->contentDensity ?? 'compact';
    }
    
    /**
     * Controls the size of widgets: cozy (large, touch-friendly) or compact (desktop).
     * 
     * @uxon-property content_density
     * @uxon-type [cozy,compact]
     * @uxon-default compact
     * 
     * @param string $value
     * @return UI5Facade
     */
    public function setContentDensity(string $value) : UI5Facade
    {
        $this->contentDensity = $value;
        return $this;
    }
    
    /**
     *
     * @return string
     */
    public function getTheme() : string
    {
        return $this->theme ?? 'sap_fiori_3';
    }
    
    /**
     * 
     * @uxon-property theme
     * @uxon-type [sap_belize,sap_fiori_3,sap_fiori_3_dark,sap_horizon,sap_horizon_dark,sap_horizon_hcw,sap_horizon_hcb]
     * @uxon-default sap_fiori_3
     * 
     * @param string $value
     * @return UI5Facade
     */
    public function setTheme(string $value) : UI5Facade
    {
        $this->theme = $value;
        return $this;
    }
    
    /**
     * {@inheritdoc}
     * @see AbstractFacade::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if ($this->contentDensity !== null) {
            $uxon->setProperty('content_density', $this->getContentDensity());
        }
        if ($this->theme !== null) {
            $uxon->setProperty('theme', $this->getTheme());
        }
        return $uxon;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::getPageTemplateFilePathDefault()
     */
    protected function getPageTemplateFilePathDefault() : string
    {
        return $this->getApp()->getDirectoryAbsolutePath() . DIRECTORY_SEPARATOR . 'Facades' . DIRECTORY_SEPARATOR . 'Templates' . DIRECTORY_SEPARATOR . 'OpenUI5AppTemplate.html';
    }
    
    /**
     * {@inheritdoc}
     * @see AbstractAjaxFacade::getTemplateRenderer()
     */
    protected function getTemplateRenderer(WidgetInterface $widget) : FacadePageTemplateRenderer
    {
        $renderer = parent::getTemplateRenderer($widget);
        $renderer->addPlaceholder(new UI5CustomPlaceholders($this));
        return $renderer;
    }
    
    /**
     * Creates a login prompt if the request resulted in an unauthorized error.
     * 
     * In contrast to other facades, the UI5 facade has lot's of request variants, that all run into
     * the Ui5WebappRouter. Not all of them will run through UI5Facade::handle() - in fact, only
     * - The (non-AJAX) request for index.html
     * - AJAX requests for views/controllers
     * 
     * Only these request's unauthorized errors are handled here! The other requests are handled in the
     * Ui5WebappRouter!
     * 
     * For AJAX requests a special login-page will be created instead of the actually requested view or
     * controller. This page exists only in the context of the current request.
     * 
     * TODO the AJAX logic will only work with combined view-controllers because separate view and controller
     * requests will create different error pages...
     * 
     * For the index.html the regular template renderer is used, but the request gets a 401 code
     * to tell the browser, that an error occurred, prevent caching, etc.
     * 
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::createResponseUnauthorized()
     */
    protected function createResponseUnauthorized(\Throwable $exception, ServerRequestInterface $request = null, UiPageInterface $page = null) : ?ResponseInterface
    {
        if ($page === null) {
            if ($this->isRequestAjax($request)) {
                if ($exception instanceof ErrorExceptionInterface) {
                    $pageAlias = 'ERROR_' . $exception->getId();
                } else {
                    $pageAlias = 'ERROR';
                }
            } else {
                $pageAlias = $this->getWebapp()->getRootPageAlias();
            }
        }
        
        $page = $this->getWebapp()->createLoginPage($exception, $pageAlias);
        $loginPrompt = $page->getWidgetRoot();
        
        $headers = $this->buildHeadersCommon();
        
        if ($this->isRequestAjax($request)) {
            $responseBody = $this->buildHtmlHead($loginPrompt) . "\n" . $this->buildHtmlBody($loginPrompt);
            $headers = array_merge($headers, $this->buildHeadersForAjax());
        } else {
            $tplPath = $this->getPageTemplateFilePathForUnauthorized();
            $renderer = $this->getTemplateRenderer($loginPrompt);
            $responseBody = $renderer->render($tplPath);   
            $headers = array_merge($headers, $this->buildHeadersForHtml());
        }
        
        $headers = array_merge($headers, $this->buildHeadersForErrors());
        
        return new Response($exception instanceof AuthorizationExceptionInterface ? $exception->getStatusCode() : 401, $headers, $responseBody);
    }
    
    /**
     * 
     * @return string
     */
    public function getThemeHeaderColor() : string
    {
        return $this->themeHeaderColor ?? $this->getConfig()->getOption('THEME.HEADER_COLOR') ?? '';
    }
    
    /**
     * Custom background color for the shell toolbar (at the very top)
     * 
     * @uxon-property theme_header_color
     * @uxon-type color
     * 
     * @param string $value
     * @return UI5Facade
     */
    protected function setThemeHeaderColor(string $value) : UI5Facade
    {
        $this->themeHeaderColor = $value;
        return $this;
    }
    
    /**
     * 
     * @return string
     */
    public function getThemeHeaderTextColor() : string
    {
        return $this->themeHeaderTextColor ?? $this->getConfig()->getOption('THEME.HEADER_TEXT_COLOR') ?? '';
    }
    
    /**
     * Custom text/icon color for the shell toolbar (at the very top)
     * 
     * @uxon-property theme_header_text_color
     * @uxon-type color
     * 
     * @param string $value
     * @return UI5Facade
     */
    protected function setThemeHeaderTextColor(string $value) : UI5Facade
    {
        $this->themeHeaderTextColor = $value;
        return $this;
    }
    
    /**
     *
     * {@inheritdoc}
     * @see AbstractAjaxFacade::getSemanticColors()
     */
    public function getSemanticColors() : array
    {
        $colors = parent::getSemanticColors();
        if (empty($colors)) {
            $colors = [
                '~OK' => '#107e3e',
                '~WARNING' => '#df6e0c',
                '~ERROR' => '#b00'
            ];
        }
        return $colors;
    }
    
    public function getPWA($selectorOrString) : PWAInterface
    {
        $selector = $selectorOrString instanceof PWASelectorInterface ? $selectorOrString : new PWASelector($this->getWorkbench(), $selectorOrString);
        $pwa = new UI5PWA($selector, $this);
        if ($this->webapp === null) {
            $this->initWebapp($pwa->getMenuRoots()[0]->getAliasWithNamespace());
        }
        return $pwa;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildUrlToSource($configOption)
     */
    public function buildUrlToSource(string $configOption, bool $addVersionHash = false) : string
    {
        return parent::buildUrlToSource($configOption, $addVersionHash);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade::buildUrlToVendorFile()
     */
    public function buildUrlToVendorFile(string $configOption, bool $addVersionHash = false) : string
    {
        return parent::buildUrlToVendorFile($configOption, $addVersionHash);
    }

    /**
     * {@inheritDoc}
     * @see HtmlPageFacadeInterface::buildUrlToWidget()
     */
    public function buildUrlToWidget(WidgetInterface $widget, DataSheetInterface $prefillData = null) : string
    {
        $page = $widget->getPage();
        $pageUrl = $this->buildUrlToPage($page);
        
        $webappId = $page->getAliasWithNamespace();
        $webappConfig = $this->getWebappDefaultConfig($webappId);
        $webapp = new Webapp($this, $webappId, $this->getWebappFacadeFolder(), $webappConfig);
        $pageUrl .= '#/' . $webapp->getViewNameWithoutNamespace($widget);

        if ($prefillData !== null) {
            $prefillUrl = urlencode('{"data":' . $prefillData->exportUxonObject()->toJson() . '}');
            $pageUrl .= '/' . $prefillUrl;
        }
        
        return $pageUrl;
    }

    /**
     * {@inheritDoc}
     * @see TourableFacadeInterface::getTourDriver()
     */
    public function getTourDriver(WidgetInterface $widget): TourDriverInterface
    {
        // TODO create a separate tour driver for very view/controller?
        return $this->tourDriver;
    }

    /**
     * Returns the widget that the facade would render for this URL
     *
     * E.g. http://127.0.0.1/exface/my.app.root_alias.html#/my.app.page_alias.widget_id/... -> `NavTiles` of page `exface.core.administration`
     * because this is the root widget of the administration page
     *
     * @param UriInterface|string $url
     * @return WidgetInterface
     */
    public function findUrlWidget(UriInterface|string $url) : WidgetInterface
    {
        $uri = is_string($url) ? new Uri($url) : $url;
        // `/my.app.page_alias.widget_id/...`
        $hash = $uri->getFragment();
        if (! $hash) {
            return parent::findUrlWidget($uri);
        }
        // `my.app.page_alias.widget_id/...`
        $hash = ltrim($hash, '/');
        // `my.app.page_alias.widget_id`
        $hash = StringDataType::substringBefore($hash, '/', $hash);
        // Explode by `.`, but make 4 parts at most. Theoretically there can be more due to widget id spaces: e.g.
        // `my.app.page_alias.id_space.widget_id`
        $parts = explode('.', $hash, 4);
        switch (count($parts)) {
            // Page alias and widget id: `my.app.page_alias.widget_id`
            case 4: 
            // page alias without widget id: `my.app.page_alias`
            case 3:
                $pageAlias = $parts[0] . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER . $parts[1] . AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER . $parts[2];
                $widgetId = $parts[3] ?? null;
                break;
            // Page alias without namespace and widget id: `page_alias.widget_id`
            case 2:
            // Page alias without namespace and without widget id: `page-alias`
            case 1:
                $pageAlias = $parts[0];
                $widgetId = $parts[1] ?? null;
                break;
            default:
                throw new FacadeRoutingError('Cannot parse URL `' . $uri->__toString() . '`');
        }
        $page = UiPageFactory::createFromModel($this->getWorkbench(), $pageAlias);
        if ($widgetId !== null) {
            $widget = $page->getWidget($widgetId);
        } else {
            $widget = $page->getWidgetRoot();
        }
        return $widget;
    }
}