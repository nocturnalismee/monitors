const STORAGE_KEY = "monitors_last_alert_id";
const MAX_POPUPS_PER_POLL = 3;
const MAX_VISIBLE_TOASTS = 3;
const FRESH_ALERT_WINDOW_MS = 2 * 60 * 1000;

// One-time migration from the pre-rename key (prevents re-toasting old alerts).
try {
  if (!localStorage.getItem(STORAGE_KEY)) {
    const legacy = localStorage.getItem("servmon_last_alert_id");
    if (legacy !== null) {
      localStorage.setItem(STORAGE_KEY, legacy);
      localStorage.removeItem("servmon_last_alert_id");
    }
  }
} catch (err) {
  console.error(err);
}

let monitorsLastAlertId = Number(localStorage.getItem(STORAGE_KEY)) || 0;
let monitorsAlertsInitialized = monitorsLastAlertId > 0;

// Depends on: common.js (Monitors namespace, loaded via layouts/head.php).
// var (not const): dashboard.js / public.js alias the same name on shared pages.
var SM = window.SM ?? window.Monitors;

// Browsers only allow audio after the user has interacted with the document
// (Chrome: NotAllowedError, Safari: needs the element primed inside a gesture).
// Keep one shared, preloaded element and unlock it on the first interaction.
const alertAudio = {
  el: null,
  unlocked: false,
  blocked: false,
  hintShown: false,
  pendingBeep: false,
};

function alertVolume() {
  return Math.max(0, Math.min(10, Number(window.MONITORS_ALERT_SOUND_VOLUME ?? 8))) / 10;
}

function getAlertAudio() {
  if (alertAudio.el) return alertAudio.el;
  const url = window.MONITORS_ALERT_SOUND_URL || "";
  if (!url) return null;
  const audio = new Audio(url);
  audio.preload = "auto";
  alertAudio.el = audio;
  return audio;
}

function showSoundHint() {
  if (alertAudio.hintShown) return;
  const container = document.getElementById("monitors-alert-toast-container");
  if (!container) return;
  alertAudio.hintShown = true;
  const div = document.createElement("div");
  div.className = "toast align-items-center border-0 toast-severity toast-severity-warning";
  div.setAttribute("role", "status");
  div.setAttribute("aria-live", "polite");
  div.innerHTML = `
    <div class="d-flex">
      <div class="toast-body">
        <strong>Alert sound is blocked</strong><br>
        Click anywhere on the page to enable notification sounds.
      </div>
      <button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
    </div>
  `;
  container.appendChild(div);
  if (window.bootstrap?.Toast) {
    new bootstrap.Toast(div, { autohide: false }).show();
  }
}

function unlockAlertAudio() {
  const audio = getAlertAudio();
  if (!audio || alertAudio.unlocked) return;
  const previousVolume = audio.volume;
  audio.muted = true;
  const restore = () => {
    audio.pause();
    try {
      audio.currentTime = 0;
    } catch (err) {}
    audio.muted = false;
    audio.volume = previousVolume;
  };
  try {
    const playPromise = audio.play();
    if (playPromise && typeof playPromise.then === "function") {
      playPromise
        .then(() => {
          restore();
          alertAudio.unlocked = true;
          alertAudio.blocked = false;
          if (alertAudio.pendingBeep) {
            alertAudio.pendingBeep = false;
            playAlertBeep();
          }
        })
        .catch(() => {
          audio.muted = false;
          audio.volume = previousVolume;
        });
    } else {
      restore();
      alertAudio.unlocked = true;
    }
  } catch (err) {
    audio.muted = false;
    audio.volume = previousVolume;
  }
}

function playAlertBeep() {
  if (window.MONITORS_ALERT_SOUND_ENABLED === false) return;
  const audio = getAlertAudio();
  if (!audio) return;
  audio.volume = alertVolume();
  try {
    audio.currentTime = 0;
  } catch (err) {}
  const playPromise = audio.play();
  if (playPromise && typeof playPromise.then === "function") {
    playPromise
      .then(() => {
        alertAudio.unlocked = true;
        alertAudio.blocked = false;
      })
      .catch((err) => {
        if (err && err.name === "NotAllowedError") {
          alertAudio.blocked = true;
          alertAudio.pendingBeep = true;
          showSoundHint();
          return;
        }
        console.error(err);
      });
    return;
  }
  alertAudio.unlocked = true;
}

function handleAlertSoundGesture() {
  document.removeEventListener("pointerdown", handleAlertSoundGesture, true);
  document.removeEventListener("keydown", handleAlertSoundGesture, true);
  unlockAlertAudio();
}

document.addEventListener("pointerdown", handleAlertSoundGesture, true);
document.addEventListener("keydown", handleAlertSoundGesture, true);

document.querySelectorAll("[data-alert-sound-test]").forEach((button) => {
  button.addEventListener("click", () => {
    playAlertBeep();
  });
});

function updateLastAlertId(id) {
  const numericId = Number(id);
  if (numericId > monitorsLastAlertId) {
    monitorsLastAlertId = numericId;
    localStorage.setItem(STORAGE_KEY, monitorsLastAlertId);
  }
}

function showAlertToast(alert) {
  const container = document.getElementById("monitors-alert-toast-container");
  if (!container) return;

  while (container.children.length >= MAX_VISIBLE_TOASTS) {
    container.firstElementChild?.remove();
  }

  const div = document.createElement("div");
  const severity = SM.alertSeverity(alert.severity);
  const closeBtnClass =
    severity === "warning" || severity === "info"
      ? "btn-close"
      : "btn-close btn-close-white";
  div.className = `toast align-items-center border-0 toast-severity toast-severity-${severity}`;
  div.setAttribute("role", "alert");
  div.setAttribute("aria-live", "assertive");
  div.setAttribute("aria-atomic", "true");
  div.innerHTML = `
    <div class="d-flex">
      <div class="toast-body">
        <strong>${SM.escapeHtml(alert.title || "Alert")}</strong><br>
        ${SM.escapeHtml(alert.message || "")}
      </div>
      <button type="button" class="${closeBtnClass} me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
    </div>
  `;
  container.appendChild(div);
  const toast = new bootstrap.Toast(div, { delay: 12000 });
  toast.show();
}

function isFreshAlert(alert) {
  const rawTimestamp = String(alert.created_at || "").trim();
  if (!rawTimestamp) return false;

  const timestamp = Date.parse(rawTimestamp.replace(" ", "T"));
  if (Number.isNaN(timestamp)) return false;

  const age = Date.now() - timestamp;
  return age >= -5000 && age <= FRESH_ALERT_WINDOW_MS;
}

async function pollAlerts() {
  const endpoint = window.MONITORS_API_ALERTS;
  if (!endpoint) return;
  try {
    // Attempt to grab any missed alerts since the browser last checked in
    const response = await fetch(`${endpoint}?since_id=${monitorsLastAlertId}&limit=20`, { headers: { Accept: "application/json" } });
    if (!response.ok) return false;
    const rows = await response.json();
    if (!Array.isArray(rows)) return false;
    if (rows.length === 0) return true;

    consumeAlertRows(rows);
    return true;
  } catch (err) {
    console.error(err);
    return false;
  }
}

function consumeAlertRows(rows) {

    if (!monitorsAlertsInitialized) {
      // First ever page load for a brand new browser - fast forward silently
      rows.forEach((row) => {
        updateLastAlertId(row.id);
      });
      monitorsAlertsInitialized = true;
      return;
    }

    // Sort to handle oldest first so popup stacking makes temporal sense
    rows.sort((a, b) => Number(a.id || 0) - Number(b.id || 0));

    // Do not replay stale alerts after the browser was closed or suspended.
    // All rows still advance the watermark below, so they are treated as read.
    const freshRows = rows.filter(isFreshAlert);
    const popupsToShow = freshRows.slice(-MAX_POPUPS_PER_POLL);

    popupsToShow.forEach((row) => {
      showAlertToast(row);
    });

    // Crucially, update the high watermark ID for ALL rows retrieved (even the ones we muted)
    rows.forEach((row) => {
      updateLastAlertId(row.id);
    });

    if (popupsToShow.length > 0) {
      playAlertBeep();
    }
}

let monitorsStreamFallbackStarted = false;
function startAlertPollingFallback() {
  if (monitorsStreamFallbackStarted) return;
  monitorsStreamFallbackStarted = true;
  pollAlerts();
  if (window.Monitors?.startPoller) {
    window.Monitors.startPoller(pollAlerts, { baseMs: 15000, maxMs: 120000 });
  }
}

const ALERT_STREAM_RETRY_MS = [2000, 4000, 8000, 16000, 30000, 60000];

function startAlertStream() {
  const streamEndpoint = window.MONITORS_ALERT_STREAM;
  if (!streamEndpoint || typeof EventSource === "undefined") {
    startAlertPollingFallback();
    return;
  }
  const stream = new EventSource(`${streamEndpoint}?since_id=${monitorsLastAlertId}`, { withCredentials: true });
  let retries = 0;
  stream.addEventListener("alert", (event) => {
    try {
      consumeAlertRows([JSON.parse(event.data)]);
    } catch (err) {
      console.error(err);
    }
  });
  stream.addEventListener("open", () => {
    retries = 0;
  });
  stream.addEventListener("error", () => {
    stream.close();
    if (retries >= ALERT_STREAM_RETRY_MS.length) {
      startAlertPollingFallback();
      return;
    }
    const delay = ALERT_STREAM_RETRY_MS[retries++];
    const retryAlertStream = () => {
      if (document.visibilityState !== "visible") {
        setTimeout(retryAlertStream, delay);
        return;
      }
      startAlertStream();
    };
    setTimeout(retryAlertStream, delay);
  });
}

startAlertStream();
