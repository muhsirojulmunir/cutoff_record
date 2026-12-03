(() => {
  const saveShopId = (val) => {
    const num = Number(val);
    if (Number.isFinite(num) && num > 0) {
      window.__RECORD_SHOPEE_SHOP_ID__ = num;
      try {
        sessionStorage.setItem("__record_shopee_shop_id", String(num));
      } catch (_) {}
    }
  };

  const inspectBody = (body) => {
    if (!body || typeof body !== "string") return;
    try {
      const parsed = JSON.parse(body);
      if (parsed && parsed.shop_id) {
        saveShopId(parsed.shop_id);
      }
    } catch (_) {}
  };

  const origFetch = window.fetch;
  if (typeof origFetch === "function") {
    window.fetch = function (input, init) {
      try {
        const url = typeof input === "string" ? input : input?.url || "";
        if (url.includes("free_sample") && init && typeof init.body === "string") {
          inspectBody(init.body);
        }
      } catch (_) {}
      return origFetch.apply(this, arguments);
    };
  }

  const origSend = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.send = function (body) {
    try {
      if (typeof body === "string" && body.includes("shop_id")) {
        inspectBody(body);
      }
    } catch (_) {}
    return origSend.apply(this, arguments);
  };
})();
