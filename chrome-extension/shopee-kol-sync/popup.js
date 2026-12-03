const webUrlEl = document.getElementById("webUrl");
const syncTokenEl = document.getElementById("syncToken");
const shopIdEl = document.getElementById("shopId");
const btnSync = document.getElementById("btnSync");
const statusBox = document.getElementById("statusBox");

chrome.storage.local.get(["webUrl", "syncToken", "shopId"], (saved) => {
  webUrlEl.value = saved.webUrl || "https://cutoff.recordshoes.com";
  syncTokenEl.value = saved.syncToken || "";
  shopIdEl.value = saved.shopId || "";
});

function showStatus(isOk, text) {
  statusBox.className = isOk ? "status ok" : "status err";
  statusBox.textContent = text;
}

btnSync.addEventListener("click", () => {
  const webUrl = webUrlEl.value.trim() || "https://cutoff.recordshoes.com";
  const syncToken = syncTokenEl.value.trim();
  const shopId = shopIdEl.value.trim();

  chrome.storage.local.set({ webUrl, syncToken, shopId });

  btnSync.disabled = true;
  btnSync.textContent = "Sedang menarik data Shopee...";
  statusBox.className = "status";

  chrome.runtime.sendMessage(
    {
      type: "SYNC_SHOPEE_KOL",
      webUrl,
      syncToken,
      shopId: shopId ? Number(shopId) : 0,
    },
    (res) => {
      btnSync.disabled = false;
      btnSync.textContent = "Sync Semua Sampel KOL ke Web";

      if (chrome.runtime.lastError) {
        showStatus(false, chrome.runtime.lastError.message);
        return;
      }

      if (!res?.ok) {
        showStatus(false, res?.error || "Gagal sinkronisasi.");
        return;
      }

      if (res.shopId && !shopIdEl.value) {
        shopIdEl.value = String(res.shopId);
        chrome.storage.local.set({ shopId: String(res.shopId) });
      }

      showStatus(
        true,
        `${res.message} (Ditemukan di Shopee: ${res.totalFetched}, baru: ${res.created}, diperbarui: ${res.updated}).`
      );
    }
  );
});
