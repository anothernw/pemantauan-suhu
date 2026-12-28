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
  } else {
    sensorValid = false;
    Serial.println("[SENSOR] Gagal membaca sensor!");
  }
}

// =====================================================
// CAPTIVE PORTAL (WIFIMANAGER)
// =====================================================
void onSavePortalCallback() {
  shouldSavePortal = true;
}

void startWiFiPortal(bool forcePortal) {
  shouldSavePortal = false;
  WiFiManager wm;
  wm.setSaveConfigCallback(onSavePortalCallback);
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

  bool connected = false;
  if (forcePortal) {
    digitalWrite(LED_STATUS_PIN, HIGH);
    connected = wm.startConfigPortal(AP_PORTAL_SSID, AP_PORTAL_PASS);
  } else {
    connected = wm.autoConnect(AP_PORTAL_SSID, AP_PORTAL_PASS);
  }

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

  if (connected && WiFi.status() == WL_CONNECTED) {
    Serial.println("[WIFI] Terhubung! IP: " + WiFi.localIP().toString());
    configTime(GMT_OFFSET_SEC, DAYLIGHT_OFFSET, NTP_SERVER_1, NTP_SERVER_2);
    blinkLed(2, 120);
  }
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
      startWiFiPortal(true);
    }
  } else {
    btnPressStart = 0;
  }
}

// =====================================================
// UPLOAD DATA KE SERVER
// =====================================================
void uploadData() {
  if (millis() - lastUploadTime < UPLOAD_INTERVAL_MS) return;
  lastUploadTime = millis();

  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("[WIFI] Terputus, mencoba reconnect...");
    blinkLed(3, 100);
    if (millis() - lastWiFiRetry > 20000) {
      lastWiFiRetry = millis();
      WiFi.reconnect();
    }
    return;
  }

  if (!sensorValid) {
    blinkLed(3, 100);
    return;
  }

  float suhu = suhuRaw + offsetSuhu;
  float humi = humiRaw + offsetHumi;

  StaticJsonDocument<384> doc;
  doc["api_key"]     = cfgApiKey;
  doc["room_code"]   = cfgRoomCode;
  doc["room_name"]   = cfgRoomName;
  doc["temperature"] = round(suhu * 100.0) / 100.0;
  doc["humidity"]    = round(humi * 100.0) / 100.0;
  doc["temp_raw"]    = round(suhuRaw * 100.0) / 100.0;
  doc["humi_raw"]    = round(humiRaw * 100.0) / 100.0;
  doc["offset_temp"] = offsetSuhu;
  doc["offset_humi"] = offsetHumi;
  doc["variant"]     = "esp32_standalone";
  doc["sensor"]      = SENSOR_LABEL;
  doc["rssi"]        = WiFi.RSSI();
  doc["firmware"]    = FIRMWARE_VERSION;

  String payload;
  serializeJson(doc, payload);

  WiFiClient client;
  HTTPClient http;
  http.setTimeout(5000);
  if (!http.begin(client, cfgServerUrl)) {
    blinkLed(3, 100);
    return;
  }
  http.addHeader("Content-Type", "application/json");
  if (cfgApiKey.length() > 0) {
    http.addHeader("X-API-Key", cfgApiKey);
  }

  int code = http.POST(payload);
  if (code == 200) {
    Serial.printf("[OK] %s | T=%.2f C | H=%.2f %% | RSSI=%d dBm\n",
                  cfgRoomCode.c_str(), suhu, humi, WiFi.RSSI());
    blinkLed(1, 80);
  } else {
    Serial.printf("[GAGAL] HTTP %d -> %s\n", code, cfgServerUrl.c_str());
    blinkLed(3, 100);
  }
  http.end();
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
  startWiFiPortal(false);
}

void loop() {
  checkPortalButton();
  bacaSensor();
  uploadData();
}
