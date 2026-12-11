# Slick Gallery in UI5

[UI5ImageGallery](../../Facades/Elements/UI5ImageGallery.php) registers the shared gallery assets with the UI5 controller and initializes Slick after rendering the HTML control. See Core's [Slick Gallery guide](https://github.com/exface/core/blob/1.x-dev/Docs/developer_docs/Facades/Common_JS_libraries/SlickGallery.md) for gallery behavior and regression checks, and [File uploads](https://github.com/exface/core/blob/1.x-dev/Docs/developer_docs/Facades/Common_JS_libraries/File_uploads.md) for shared upload configuration and helpers.

## Upload integration

- Instant uploads use the configured action through the UI5 server adapter. The HTTP adapter reports XHR upload progress; the offline wrapper forwards the progress callback without adding it to the action payload. During an offline queue handoff, the progress indicator remains indeterminate.
- For deferred uploads, the facade applies widget links through a JSON model before handing the row to Core's gallery store. The configured `upload_edit_popup` opens as a popover anchored to the pending slide's edit button. Confirming the edit updates the pending row locally.

## Regression checks

Configure a gallery button with `"bind_to_double_click": true`. Double-click a saved thumbnail and verify that the action receives that thumbnail's row instead of opening the lightbox. With multiple bound buttons, verify that an action that declines to run allows the next button to run. Without a binding, double-click opens the lightbox by default; the Zoom toolbar button remains available in either case.

In both Quartz (`sap_fiori_3`) and Horizon (`sap_horizon`), click empty gallery space and select a thumbnail. The paste focus outline uses the active theme's focus width, style, and color. The inset selection border uses the theme's list selection border color and does not change the thumbnail size.

Repeat the instant-upload checklist with offline queuing enabled. Verify that an upload accepted by the queue clears the progress indicator without requiring a network progress event.
