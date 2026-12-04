<?php

   // Based on the following article from Microsoft:
   // http://support.microsoft.com/kb/323308
   // Internet Explorer file downloads over SSL do not work with the cache control headers.  This issue 
   // would prevent PDFs from being downloaded.
   
   // We can control the cache control HTTP headers sent to the client (specifically Internet Explorer browsers) such 
   // that 'no-store' and 'no-cache' are absent.  In doing so, we permit the client to cache the contents, and subsequently
   // allow for PDFs to be downloaded properly.
         
   if (
      isset($_REQUEST['operation']) &&
      ($_REQUEST['operation'] == 'download_report') &&
      preg_match('/MSIE/', $_SERVER['HTTP_USER_AGENT'])
   ) {
      session_cache_limiter("private");
   }

   require_once dirname(__FILE__).'/../../configuration/linker.php';
    \xd_security\start_session();
    session_write_close();

	$returnData = array();
	
	set_time_limit(0);
	
	// --------------------
	
	$controller = new XDController(array(STATUS_LOGGED_IN));

	$controller->registerOperation('enum_available_charts');
	$controller->registerOperation('enum_reports');
	//$controller->registerOperation('get_charts');
	$controller->registerOperation('get_new_report_name');		
   $controller->registerOperation('get_preview_data');	
	$controller->registerOperation('remove_chart_from_pool');
	$controller->registerOperation('remove_report_by_id');
   $controller->registerOperation('save_report');
	$controller->registerOperation('send_report');
	$controller->registerOperation('download_report');
	$controller->registerOperation('fetch_report_data');									

	$controller->registerOperation('enum_templates');	
	$controller->registerOperation('build_from_template');	
		 			
try {
    $controller->invoke('REQUEST');
} catch (SessionExpiredException $see) {
    // Report downloads are opened directly in the browser (not via an
    // XHR from the portal), so the default JSON error would be shown to
    // the user as raw text. Present a human readable page instead.
    if (isset($_REQUEST['operation']) && $_REQUEST['operation'] === 'download_report') {
        $portalUrl = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
        try {
            $portalTitle = xd_utilities\getConfiguration('general', 'title');
        } catch (Exception $e) {
            $portalTitle = 'XDMoD';
        }
        $url = htmlspecialchars($portalUrl, ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars($portalTitle, ENT_QUOTES, 'UTF-8');
        $jsPortalUrl = json_encode($portalUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        http_response_code(401);
        header('Content-Type: text/html; charset=UTF-8');
        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <title>Session Expired - $title</title>
    <link rel="shortcut icon" href="{$url}gui/icons/favicon_static.ico">

HTML;
        // Same ExtJS library and gray theme as the portal.
        ExtJS::loadSupportScripts($url . 'gui/lib');
        echo <<<HTML
    <script type="text/javascript">
        Ext.onReady(function () {
            var portalUrl = $jsPortalUrl;
            // Matches the portal's own session expired window
            // (XDMoD.SessionManager._sessionExpiredNotification).
            new Ext.Window({
                title: 'Session Expired',
                closable: false,
                resizable: false,
                draggable: false,
                modal: true,
                width: 380,
                autoHeight: true,
                padding: 10,
                contentEl: 'session-expired-message',
                bbar: {
                    items: [
                        '->',
                        new Ext.Button({
                            text: 'Log In',
                            handler: function () {
                                location.href = portalUrl;
                            }
                        })
                    ]
                }
            }).show();
        });
    </script>
</head>
<body>
    <div id="session-expired-message">
        <p>Your session has expired, so the report could not be downloaded.</p>
        <p style="margin-top: 8px;">Please log in again and download the report from the Report Generator tab.</p>
        <noscript>
            <p style="margin-top: 8px;"><a href="$url">Log in to XDMoD</a></p>
        </noscript>
    </div>
</body>
</html>

HTML;
        exit;
    }
    throw $see;
}

?>
