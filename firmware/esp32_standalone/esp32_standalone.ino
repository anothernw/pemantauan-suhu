/**
 * ============================================================================
 * ThermoGuard IoT — Firmware Varian B: ESP32 Standalone (Tanpa Layar Sentuh)
 * Board  : ESP32 DevKit V1 (30-pin atau 38-pin)
 * Sensor : DHT22 atau SHT31 (pilih melalui #define di config.h)
 * Fitur  :
 *   - Hemat biaya & daya (headless node untuk ruangan tanpa display lokal)
 *   - Captive Portal (WiFiManager): atur WiFi, Server URL, API Key, Kode Ruangan,
 *     serta Offset Kalibrasi Suhu & Kelembaban langsung dari HP/browser
 *   - Tahan tombol BOOT (GPIO 0) selama 3 detik kapan saja untuk membuka Portal Setup
 *   - Pola kedip LED Built-in (GPIO 2) sebagai indikator status operasional:
 *       * Nyala terus      = Mode Captive Portal (hubungkan HP ke AP setup)
 *       * Kedip 1x singkat = Upload data ke server BERHASIL
 *       * Kedip cepat 3x   = Error sensor atau gagal terhubung ke server/WiFi
 * ============================================================================
 */

#include <Arduino.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiManager.h>
#include <ArduinoJson.h>
#include <Preferences.h>
#include <Wire.h>
#include <time.h>

#include "config.h"

#if defined(SENSOR_TYPE_DHT22)
  #include <DHT.h>
  DHT dht(DHT_PIN, DHT22);
  const char* SENSOR_LABEL = "DHT22";
#elif defined(SENSOR_TYPE_SHT31)
  #include <Adafruit_SHT31.h>
  Adafruit_SHT31 sht31 = Adafruit_SHT31();
  bool sht31Ready = false;
  const char* SENSOR_LABEL = "SHT31";
#else
  #error "Pilih salah satu sensor di config.h: SENSOR_TYPE_DHT22 atau SENSOR_TYPE_SHT31"
#endif

Preferences prefs;

// ================= KONFIGURASI TERSIMPAN (NVS) =================
String cfgServerUrl = DEFAULT_SERVER_URL;
String cfgApiKey    = DEFAULT_API_KEY;
String cfgRoomCode  = DEFAULT_ROOM_CODE;
String cfgRoomName  = DEFAULT_ROOM_NAME;
float  offsetSuhu   = 0.0f;
float  offsetHumi   = 0.0f;

// ================= STATE =================
float suhuRaw = NAN;
float humiRaw = NAN;
bool  sensorValid = false;
bool  shouldSavePortal = false;

unsigned long lastSensorRead = 0;
unsigned long lastUploadTime = 0;
unsigned long lastWiFiRetry  = 0;
unsigned long btnPressStart  = 0;

// ================= PENYANGGA SAAT SERVER/WIFI MATI =================
// Umur data dihitung dari millis(), jadi tetap benar walau NTP tidak tersedia.
// Tersimpan di RAM: hilang bila perangkat mati listrik.
struct Sample { uint32_t at; int16_t t, h, tr, hr; };  // nilai x100
Sample   backlog[BACKLOG_MAX];
int      backlogHead  = 0;   // indeks data tertua
int      backlogCount = 0;
bool     inOutage     = false;
uint32_t lastBuffered = 0;
bool     ntpStarted   = false;
int      sensorFailCount = 0;

// =====================================================
// HELPER LED STATUS
// =====================================================
void blinkLed(int count, int durationMs) {
  for (int i = 0; i < count; i++) {
    digitalWrite(LED_STATUS_PIN, HIGH);
    delay(durationMs);
    digitalWrite(LED_STATUS_PIN, LOW);
    if (i < count - 1) delay(durationMs);
  }
}

// =====================================================
// PREFERENCES (NVS)
// =====================================================
void loadConfig() {
  prefs.begin("thermoguard", true);
  cfgServerUrl = prefs.getString("server_url", DEFAULT_SERVER_URL);
  cfgApiKey    = prefs.getString("api_key", DEFAULT_API_KEY);
  cfgRoomCode  = prefs.getString("room_code", DEFAULT_ROOM_CODE);
  cfgRoomName  = prefs.getString("room_name", DEFAULT_ROOM_NAME);
  offsetSuhu   = prefs.getFloat("os", 0.0f);
  offsetHumi   = prefs.getFloat("oh", 0.0f);
  prefs.end();
}

void saveConfig() {
  prefs.begin("thermoguard", false);
  prefs.putString("server_url", cfgServerUrl);
  prefs.putString("api_key", cfgApiKey);
  prefs.putString("room_code", cfgRoomCode);
  prefs.putString("room_name", cfgRoomName);
  prefs.putFloat("os", offsetSuhu);
  prefs.putFloat("oh", offsetHumi);
  prefs.end();
}

// =====================================================
// SENSOR FISIK
// =====================================================
void initSensor() {
#if defined(SENSOR_TYPE_DHT22)
  dht.begin();
#elif defined(SENSOR_TYPE_SHT31)
  Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN);
  sht31Ready = sht31.begin(SHT31_ADDR);
  if (!sht31Ready) {
    Serial.println("[SENSOR] SHT31 tidak ditemukan di alamat 0x44!");
  }
#endif
}

void bacaSensor() {
  if (millis() - lastSensorRead < SENSOR_INTERVAL_MS) return;
  lastSensorRead = millis();

  float t = NAN;
  float h = NAN;

#if defined(SENSOR_TYPE_DHT22)
  t = dht.readTemperature();
  h = dht.readHumidity();
#elif defined(SENSOR_TYPE_SHT31)
  if (!sht31Ready) {
    sht31Ready = sht31.begin(SHT31_ADDR);
  }
  if (sht31Ready) {
    t = sht31.readTemperature();
    h = sht31.readHumidity();
  }
#endif

  if (!isnan(t) && !isnan(h) && t > -40.0f && t < 125.0f && h >= 0.0f && h <= 100.0f) {
    suhuRaw = t;
    humiRaw = h;
    sensorValid = true;
    sensorFailCount = 0;
  } else {
    // Satu-dua kali gagal baca itu wajar pada DHT22; anggap rusak setelah gagal berturut-turut
    if (sensorFailCount < SENSOR_FAIL_LIMIT) sensorFailCount++;
    if (sensorFailCount >= SENSOR_FAIL_LIMIT) sensorValid = false;
    Serial.println("[SENSOR] Gagal membaca sensor!");
  }
}

// =====================================================
// CAPTIVE PORTAL (WIFIMANAGER)
// =====================================================
void onSavePortalCallback() {
  shouldSavePortal = true;
}

void startWiFiPortal() {
  shouldSavePortal = false;
  WiFiManager wm;
  wm.setSaveConfigCallback(onSavePortalCallback);
  wm.setSaveParamsCallback(onSavePortalCallback);  // simpan URL/kode walau WiFi gagal tersambung
  wm.setConfigPortalTimeout(PORTAL_TIMEOUT_SEC);

  char bufServer[160];
  char bufKey[64];
  char bufCode[50];
  char bufName[64];
  char bufOffT[12];
  char bufOffH[12];

  cfgServerUrl.toCharArray(bufServer, sizeof(bufServer));
  cfgApiKey.toCharArray(bufKey, sizeof(bufKey));
  cfgRoomCode.toCharArray(bufCode, sizeof(bufCode));
  cfgRoomName.toCharArray(bufName, sizeof(bufName));
  dtostrf(offsetSuhu, 1, 1, bufOffT);
  dtostrf(offsetHumi, 1, 1, bufOffH);

  WiFiManagerParameter pServer("server", "Server Ingest URL", bufServer, sizeof(bufServer) - 1);
  WiFiManagerParameter pKey("apikey", "Device API Key", bufKey, sizeof(bufKey) - 1);
  WiFiManagerParameter pCode("roomcode", "Kode Ruangan (unik)", bufCode, sizeof(bufCode) - 1);
  WiFiManagerParameter pName("roomname", "Nama Ruangan", bufName, sizeof(bufName) - 1);
  WiFiManagerParameter pOffT("offt", "Offset Kalibrasi Suhu (C, contoh: -0.5)", bufOffT, sizeof(bufOffT) - 1);
  WiFiManagerParameter pOffH("offh", "Offset Kalibrasi Kelembaban (%, contoh: 1.0)", bufOffH, sizeof(bufOffH) - 1);

  wm.addParameter(&pServer);
  wm.addParameter(&pKey);
  wm.addParameter(&pCode);
  wm.addParameter(&pName);
  wm.addParameter(&pOffT);
  wm.addParameter(&pOffH);

  wm.setAPCallback([](WiFiManager*) {
    Serial.println("[PORTAL] Mode konfigurasi aktif. Hubungkan ke WiFi: " AP_PORTAL_SSID);
    digitalWrite(LED_STATUS_PIN, HIGH);
  });

  bool connected = wm.startConfigPortal(AP_PORTAL_SSID, AP_PORTAL_PASS);

  digitalWrite(LED_STATUS_PIN, LOW);

  if (shouldSavePortal) {
    cfgServerUrl = String(pServer.getValue());
    cfgApiKey    = String(pKey.getValue());
    cfgRoomCode  = String(pCode.getValue());
    cfgRoomName  = String(pName.getValue());
    offsetSuhu   = String(pOffT.getValue()).toFloat();
    offsetHumi   = String(pOffH.getValue()).toFloat();
    cfgServerUrl.trim();
    cfgApiKey.trim();
    cfgRoomCode.trim();
    cfgRoomName.trim();
    saveConfig();
    Serial.println("[CONFIG] Konfigurasi disimpan ke NVS.");
  }

  if (connected) {
    Serial.println("[WIFI] Terhubung! IP: " + WiFi.localIP().toString());
    blinkLed(2, 120);
  }
  if (!connected) {
    WiFi.mode(WIFI_STA);
    if (wm.getWiFiIsSaved()) WiFi.begin();
  }
}

// Dipanggil saat boot. Portal hanya terbuka bila belum ada WiFi tersimpan; selain itu perangkat
// langsung memantau dan menyambung di latar belakang.
void connectWiFi() {
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFiManager wm;
  if (wm.getWiFiIsSaved()) {
    WiFi.begin();
  } else {
    startWiFiPortal();
  }
}

void startNtpOnce() {
  if (ntpStarted || WiFi.status() != WL_CONNECTED) return;
  configTime(GMT_OFFSET_SEC, DAYLIGHT_OFFSET, NTP_SERVER_1, NTP_SERVER_2);
  ntpStarted = true;
}

// =====================================================
// CEK TOMBOL BOOT (TAHAN 3 DETIK UNTUK SETUP PORTAL)
// =====================================================
void checkPortalButton() {
  if (digitalRead(PORTAL_BTN_PIN) == LOW) {
    if (btnPressStart == 0) {
      btnPressStart = millis();
    } else if (millis() - btnPressStart >= BTN_HOLD_MS) {
      btnPressStart = 0;
      Serial.println("[BTN] Tombol BOOT ditahan 3 detik -> Membuka Captive Portal...");
      startWiFiPortal();
    }
  } else {
    btnPressStart = 0;
  }
}

// =====================================================
// UPLOAD DATA KE SERVER
// =====================================================
float suhuTerkalibrasi() { return suhuRaw + offsetSuhu; }
float humiTerkalibrasi() { return constrain(humiRaw + offsetHumi, 0.0f, 100.0f); }

double bulat2(float v) { return round(v * 100.0) / 100.0; }

int postJson(const String &payload, String &resp) {
  WiFiClient client;
  HTTPClient http;
  http.setConnectTimeout(2000);
  http.setTimeout(4000);
  if (!http.begin(client, cfgServerUrl)) return -1;
  http.addHeader("Content-Type", "application/json");
  if (cfgApiKey.length() > 0) http.addHeader("X-API-Key", cfgApiKey);
  int code = http.POST(payload);
  if (code == 200) resp = http.getString();
  http.end();
  return code;
}

// Simpan satu sampel tiap BACKLOG_INTERVAL_MS selama data tidak bisa dikirim
void bufferReading() {
  if (!sensorValid) return;
  if (inOutage && millis() - lastBuffered < BACKLOG_INTERVAL_MS) return;
  inOutage = true;
  lastBuffered = millis();

  Sample s;
  s.at = lastBuffered;
  s.t  = (int16_t)lroundf(suhuTerkalibrasi() * 100);
  s.h  = (int16_t)lroundf(humiTerkalibrasi() * 100);
  s.tr = (int16_t)lroundf(suhuRaw * 100);
  s.hr = (int16_t)lroundf(humiRaw * 100);

  if (backlogCount == BACKLOG_MAX) {  // penuh: buang yang tertua
    backlogHead = (backlogHead + 1) % BACKLOG_MAX;
    backlogCount--;
  }
  backlog[(backlogHead + backlogCount) % BACKLOG_MAX] = s;
  backlogCount++;
}

// Kirim satu batch per siklus agar perangkat tidak lama tertahan
void flushBacklog() {
  if (backlogCount == 0) return;
  int n = backlogCount < BACKLOG_BATCH ? backlogCount : BACKLOG_BATCH;

  DynamicJsonDocument doc(4096);
  doc["api_key"]   = cfgApiKey;
  doc["room_code"] = cfgRoomCode;
  JsonArray arr = doc.createNestedArray("backlog");
  for (int i = 0; i < n; i++) {
    const Sample &s = backlog[(backlogHead + i) % BACKLOG_MAX];
    JsonObject o = arr.createNestedObject();
    o["age_sec"]     = (uint32_t)(millis() - s.at) / 1000;
    o["temperature"] = s.t / 100.0;
    o["humidity"]    = s.h / 100.0;
    o["temp_raw"]    = s.tr / 100.0;
    o["humi_raw"]    = s.hr / 100.0;
  }
  String payload, resp;
  serializeJson(doc, payload);
  if (postJson(payload, resp) == 200) {
    backlogHead = (backlogHead + n) % BACKLOG_MAX;
    backlogCount -= n;
    Serial.printf("[BACKLOG] %d data susulan terkirim, sisa %d\n", n, backlogCount);
  }
}

void uploadData() {
  if (millis() - lastUploadTime < UPLOAD_INTERVAL_MS) return;
  lastUploadTime = millis();

  if (WiFi.status() != WL_CONNECTED) {
    blinkLed(3, 100);
    bufferReading();
    if (millis() - lastWiFiRetry > 30000) {
      lastWiFiRetry = millis();
      WiFi.reconnect();
    }
    return;
  }

  bool sensorFault = sensorFailCount >= SENSOR_FAIL_LIMIT;
  if (!sensorValid && !sensorFault) return;  // belum ada pembacaan pertama

  StaticJsonDocument<768> doc;
  doc["api_key"]   = cfgApiKey;
  doc["room_code"] = cfgRoomCode;
  doc["room_name"] = cfgRoomName;
  doc["variant"]   = "esp32_standalone";
  doc["sensor"]    = SENSOR_LABEL;
  doc["rssi"]      = WiFi.RSSI();
  doc["firmware"]  = FIRMWARE_VERSION;
  if (sensorFault) {
    doc["sensor_error"] = true;
  } else {
    doc["temperature"] = bulat2(suhuTerkalibrasi());
    doc["humidity"]    = bulat2(humiTerkalibrasi());
    doc["temp_raw"]    = bulat2(suhuRaw);
    doc["humi_raw"]    = bulat2(humiRaw);
    doc["offset_temp"] = offsetSuhu;
    doc["offset_humi"] = offsetHumi;
  }

  String payload, resp;
  serializeJson(doc, payload);
  int code = postJson(payload, resp);
  if (code != 200) {
    Serial.printf("[UPLOAD GAGAL] HTTP %d\n", code);
    blinkLed(3, 100);
    bufferReading();
    return;
  }
  if (sensorFault) {
    blinkLed(3, 100);
  } else {
    Serial.printf("[OK] %s | T=%.2f C | H=%.2f %% | RSSI=%d dBm\n",
                  cfgRoomCode.c_str(), suhuTerkalibrasi(), humiTerkalibrasi(), (int)WiFi.RSSI());
    blinkLed(1, 80);
  }
  inOutage = false;
  flushBacklog();
}

// =====================================================
// SETUP & LOOP
// =====================================================
void setup() {
  Serial.begin(115200);
  delay(300);
  Serial.println("\n=== ThermoGuard IoT (ESP32 Standalone) ===");

  pinMode(LED_STATUS_PIN, OUTPUT);
  pinMode(PORTAL_BTN_PIN, INPUT_PULLUP);
  digitalWrite(LED_STATUS_PIN, LOW);

  loadConfig();
  initSensor();
  connectWiFi();
}

void loop() {
  startNtpOnce();
  checkPortalButton();
  bacaSensor();
  uploadData();
}
