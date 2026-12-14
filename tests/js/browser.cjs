// Injected HTTP fixtures represent the same private storefront session.
module.exports = function browser(hardal, win, options) {
  options.http.bootstrap = async () => ({ owner: 'session' });
  return hardal.createBrowserApi(win, options);
};
