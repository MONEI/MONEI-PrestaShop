/**
 * "WebMCP for browser agents" is off: no MONEI tools and no origin-trial token on
 * this page. Loaded after monei.js and before any MONEI component renders (see
 * registerWebMcpAssets in monei.php).
 */
if (window.monei && typeof window.monei.disableWebMCP === 'function') {
    window.monei.disableWebMCP();
}
