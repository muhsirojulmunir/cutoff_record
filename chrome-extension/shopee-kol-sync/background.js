async function fetchShopeeSamplesInPage(manualShopId) {
  const detectShopId = () => {
    if (window.__RECORD_SHOPEE_SHOP_ID__) return Number(window.__RECORD_SHOPEE_SHOP_ID__);
    try {
      const cached = sessionStorage.getItem("__record_shopee_shop_id");
      if (cached && Number(cached) > 0) return Number(cached);
    } catch (_) {}

    // Fallback: cari dari localStorage Shopee Seller Center
    try {
      for (let i = 0; i < localStorage.length; i++) {
        const k = localStorage.key(i) || "";
        const v = localStorage.getItem(k) || "";
        const m = v.match(/"shop_id"\s*:\s*(\d{5,})/);
        if (m && Number(m[1]) > 0) return Number(m[1]);
      }
    } catch (_) {}

    if (manualShopId && Number(manualShopId) > 0) return Number(manualShopId);
    return 0;
  };

  let shopId = detectShopId();
  if (!shopId) {
    // Coba panggil info seller Shopee bila ada
    try {
      const infoRes = await fetch("https://seller.shopee.co.id/api/v2/login/", {
        method: "GET",
        credentials: "include",
      });
      if (infoRes.ok) {
        const infoJson = await infoRes.json();
        const found = infoJson?.shopid || infoJson?.shop_id || infoJson?.data?.shop_id;
        if (found && Number(found) > 0) shopId = Number(found);
      }
    } catch (_) {}
  }

  if (!shopId) {
    return {
      ok: false,
      error: "Shop ID tidak terdeteksi. Silakan refresh (F5) halaman Sampel Gratis Shopee 1x atau isi Shop ID di pengaturan ekstensi.",
    };
  }

  try {
    sessionStorage.setItem("__record_shopee_shop_id", String(shopId));
  } catch (_) {}

  // list_type: 3 = Perlu Dikirim, 4 = Dikirim, 5 = Menunggu Diposting/Selesai
  const listTypes = [3, 4, 5];
  const byOrderId = new Map();

  for (const listType of listTypes) {
    for (let pageNum = 1; pageNum <= 5; pageNum++) {
      const res = await fetch(
        "https://seller.shopee.co.id/api/v3/affiliateplatform/free_sample/order_list",
        {
          method: "POST",
          credentials: "include",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            list_type: listType,
            page_num: pageNum,
            page_size: 50,
            global_sort_type: 1,
            shop_id: shopId,
            is_expiring_request: false,
          }),
        }
      );

      if (!res.ok) {
        return {
          ok: false,
          error: `Shopee API error HTTP ${res.status} (pastikan Anda sedang login di Seller Center).`,
        };
      }

      const json = await res.json();
      if (json?.code !== 0) {
        // Lewati list_type yang mungkin tidak didukung, jangan gagalkan seluruh sync
        break;
      }

      const items = json?.data?.order_list || [];
      for (const item of items) {
        const logisticsId = String(item?.order_detail?.logistics_info?.logistics_order_id || "").trim();
        if (logisticsId.startsWith("2-")) {
          byOrderId.set(logisticsId, item);
        }
      }

      const totalCount = Number(json?.data?.total_count || 0);
      if (items.length < 50 || pageNum * 50 >= totalCount) {
        break;
      }
    }
  }

  return {
    ok: true,
    shopId,
    orders: Array.from(byOrderId.values()),
  };
}

chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
  if (message?.type !== "SYNC_SHOPEE_KOL") return false;

  (async () => {
    try {
      const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
      if (!tab?.id || !tab.url?.startsWith("https://seller.shopee.co.id/")) {
        sendResponse({
          ok: false,
          error: "Buka dulu halaman Sampel Gratis di seller.shopee.co.id sebelum menekan tombol Sync.",
        });
        return;
      }

      const execResults = await chrome.scripting.executeScript({
        target: { tabId: tab.id },
        world: "MAIN",
        func: fetchShopeeSamplesInPage,
        args: [message.shopId || 0],
      });

      const pageResult = execResults?.[0]?.result;
      if (!pageResult?.ok) {
        sendResponse({
          ok: false,
          error: pageResult?.error || "Gagal membaca daftar Sampel Gratis dari tab Shopee.",
        });
        return;
      }

      if (!Array.isArray(pageResult.orders) || pageResult.orders.length === 0) {
        sendResponse({
          ok: true,
          shopId: pageResult.shopId,
          totalFetched: 0,
          created: 0,
          updated: 0,
          skipped: 0,
          message: "Tidak ada pesanan Sampel Gratis (2-...) yang siap/sedang dikirim saat ini.",
        });
        return;
      }

      const webBaseUrl = String(message.webUrl || "https://cutoff.recordshoes.com").replace(/\/+$/, "");
      const syncToken = String(message.syncToken || "").trim();
      if (!syncToken) {
        sendResponse({
          ok: false,
          error: "Sync Token belum diisi. Masukkan token CRON_SYNC_TOKEN terlebih dahulu.",
        });
        return;
      }

      const apiRes = await fetch(`${webBaseUrl}/api/cutoff/sync-shopee-affiliate`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-Sync-Token": syncToken,
        },
        body: JSON.stringify({
          secret_token: syncToken,
          orders: pageResult.orders,
        }),
      });

      const apiJson = await apiRes.json().catch(() => ({}));
      if (!apiRes.ok || apiJson?.status !== "success") {
        sendResponse({
          ok: false,
          error: apiJson?.message || `Gagal mengirim ke Web ERP (HTTP ${apiRes.status}).`,
        });
        return;
      }

      sendResponse({
        ok: true,
        shopId: pageResult.shopId,
        totalFetched: pageResult.orders.length,
        created: apiJson.created || 0,
        updated: apiJson.updated || 0,
        skipped: apiJson.skipped || 0,
        message: apiJson.message || "Sinkronisasi selesai.",
      });
    } catch (err) {
      sendResponse({
        ok: false,
        error: err?.message || "Terjadi kesalahan saat sinkronisasi.",
      });
    }
  })();

  return true;
});
