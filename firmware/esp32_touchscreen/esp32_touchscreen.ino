/**
 * ============================================================================
 * ThermoGuard IoT — Firmware Varian A: ESP32 Layar Sentuh (CYD 2.8" TFT)
 * Board  : ESP32-2432S028R (Cheap Yellow Display / ESP32 Dev Module)
 * Sensor : DHT22 atau SHT31 (pilih melalui #define di config.h)
 * Fitur  :
 *   - UI 4 halaman non-blocking (Monitor, Menu, Kalibrasi, Info/Lisensi)
 *   - Kalibrasi offset suhu & kelembaban tersimpan di NVS (Preferences)
 *   - Captive Portal (WiFiManager) untuk atur WiFi, Server URL, API Key & Ruangan
 *   - Sinkronisasi jam otomatis via NTP (WIB)
 *   - Kirim data JSON ke /api/ingest.php & sinkronisasi ambang batas ruangan
 * ============================================================================
 */

#include <Arduino.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiManager.h>
#include <ArduinoJson.h>
#include <Preferences.h>
#include <SPI.h>
#include <Wire.h>
#include <time.h>

#include <TFT_eSPI.h>
#include <XPT2046_Touchscreen.h>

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

// ================= OBJEK HARDWARE =================
TFT_eSPI tft = TFT_eSPI();
// Layar memakai HSPI (USE_HSPI_PORT di User_Setup), jadi touch harus di VSPI karena pinnya berbeda
SPIClass touchSPI = SPIClass(VSPI);
XPT2046_Touchscreen touch(TOUCH_CS, TOUCH_IRQ);
Preferences prefs;

// ================= KONFIGURASI TERSIMPAN (NVS) =================
String cfgServerUrl = DEFAULT_SERVER_URL;
String cfgApiKey    = DEFAULT_API_KEY;
String cfgRoomCode  = DEFAULT_ROOM_CODE;
String cfgRoomName  = DEFAULT_ROOM_NAME;

float offset_suhu = 0.0f;
float offset_humi = 0.0f;
float edit_suhu   = 0.0f;  // nilai sementara di halaman kalibrasi, berlaku setelah SIMPAN
float edit_humi   = 0.0f;

// Ambang batas (otomatis disinkronkan dari server saat upload sukses)
float threshTempMin = 18.0f;
float threshTempMax = 25.0f;
float threshHumiMin = 40.0f;
float threshHumiMax = 65.0f;

// ================= STATE SENSOR & JARINGAN =================
float suhu_raw    = NAN;
float humi_raw    = NAN;
bool  sensorValid = false;
bool  serverOk    = false;

unsigned long lastSensorRead = 0;
unsigned long lastUploadTime = 0;
unsigned long lastWiFiRetry  = 0;
unsigned long lastUI         = 0;
unsigned long lastTouch      = 0;
unsigned long saveTime       = 0;

enum PageMode { PAGE_MAIN = 0, PAGE_MENU, PAGE_SETTING, PAGE_LICENSE };
PageMode currentPage = PAGE_MAIN;

bool redrawUI    = true;
bool saveSuccess = false;
bool shouldSavePortal = false;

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

// ================= WARNA UI =================
#define C_BG      0xE71C
#define C_HEADER  0x1A96
#define C_CARD    TFT_WHITE
#define C_BORDER  0xC638
#define C_NEON    0x2D9A
#define C_DIM     0x9CD3
#define C_TEXT    TFT_BLACK
#define C_GRAY    0x632C
#define C_BARBG   0xDEFB

// ================= LAYOUT =================
#define HEADER_H     42
#define CARD_TEMP_Y  54
#define CARD_TEMP_H  128
#define TEMP_LBL_Y   66
#define TEMP_NUM_Y   82
#define TEMP_BAR_Y   146
#define TEMP_STAT_Y  164
#define CARD_HUMI_Y  194
#define CARD_HUMI_H  116

#define MENU_BTN_X   16
#define MENU_BTN_W   208
#define MENU_BTN_H   48
#define MENU_KAL_Y   88
#define MENU_WIFI_Y  154
#define MENU_LIC_Y   220

// =====================================================
// PREFERENCES (NVS)
// =====================================================
void loadConfig() {
  prefs.begin("thermoguard", true);
  cfgServerUrl = prefs.getString("server_url", DEFAULT_SERVER_URL);
  cfgApiKey    = prefs.getString("api_key", DEFAULT_API_KEY);
  cfgRoomCode  = prefs.getString("room_code", DEFAULT_ROOM_CODE);
  cfgRoomName  = prefs.getString("room_name", DEFAULT_ROOM_NAME);
  offset_suhu  = prefs.getFloat("os", 0.0f);
  offset_humi  = prefs.getFloat("oh", 0.0f);
  prefs.end();
}

void saveCalib() {
  offset_suhu = edit_suhu;
  offset_humi = edit_humi;
  prefs.begin("thermoguard", false);
  prefs.putFloat("os", offset_suhu);
  prefs.putFloat("oh", offset_humi);
  prefs.end();
}

void saveNetworkConfig() {
  prefs.begin("thermoguard", false);
  prefs.putString("server_url", cfgServerUrl);
  prefs.putString("api_key", cfgApiKey);
  prefs.putString("room_code", cfgRoomCode);
  prefs.putString("room_name", cfgRoomName);
  prefs.end();
}

// =====================================================
// TOUCH MAPPING
// =====================================================
void getTouchXY(int &x, int &y) {
  TS_Point p = touch.getPoint();
  x = map(p.y, TOUCH_Y_MIN, TOUCH_Y_MAX, 0, 240);
  y = map(p.x, TOUCH_X_MIN, TOUCH_X_MAX, 0, 320);
  x = 240 - x + 10;
  x = constrain(x, 0, 239);
  y = constrain(y, 0, 319);
}

// =====================================================
// WAKTU NTP
// =====================================================
String getWaktu() {
  time_t now = time(nullptr);
  if (now < 100000) return "--:--:--";
  struct tm ti;
  localtime_r(&now, &ti);
  char buf[12];
  strftime(buf, sizeof(buf), "%H:%M:%S", &ti);
  return String(buf);
}

// =====================================================
// SENSOR FISIK (DHT22 / SHT31)
// =====================================================
void initSensor() {
#if defined(SENSOR_TYPE_DHT22)
  dht.begin();
#elif defined(SENSOR_TYPE_SHT31)
  Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN);
  sht31Ready = sht31.begin(SHT31_ADDR);
  if (!sht31Ready) {
    Serial.println("[SENSOR] SHT31 tidak terdeteksi pada alamat 0x44!");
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
    suhu_raw = t;
    humi_raw = h;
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
// STATUS & WARNA BERDASARKAN AMBANG BATAS
// =====================================================
String getStatusTemp(float t) {
  if (t < threshTempMin) return "RENDAH";
  if (t <= threshTempMax) return "NORMAL";
  if (t <= threshTempMax + 3.0f) return "HANGAT";
  return "TINGGI";
}

uint16_t getTempColor(float t) {
  if (t < threshTempMin) return TFT_CYAN;
  if (t <= threshTempMax) return TFT_GREEN;
  if (t <= threshTempMax + 3.0f) return TFT_ORANGE;
  return TFT_RED;
}

String getStatusHumi(float h) {
  if (h < threshHumiMin) return "KERING";
  if (h <= threshHumiMax) return "NORMAL";
  return "LEMBAB";
}

uint16_t getHumiColor(float h) {
  if (h < threshHumiMin) return TFT_ORANGE;
  if (h <= threshHumiMax) return TFT_CYAN;
  return TFT_BLUE;
}

// =====================================================
// KOMPONEN UI
// =====================================================
void drawBtn(int x, int y, int w, int h, String txt, uint16_t color) {
  tft.fillRect(x, y, w, h, C_CARD);
  tft.drawRect(x, y, w, h, color);
  tft.setTextColor(color, C_CARD);
  tft.setTextSize(2);
  int tx = x + (w - (int)txt.length() * 12) / 2;
  tft.setCursor(tx, y + (h - 16) / 2);
  tft.print(txt);
}

void drawHeader(const char* title, bool showSetButton) {
  tft.fillRect(0, 0, 240, HEADER_H, C_HEADER);
  tft.drawFastHLine(0, HEADER_H, 240, C_NEON);

  tft.fillRect(8, 8, 34, 24, C_HEADER);
  tft.drawRect(8, 8, 34, 24, C_NEON);
  tft.setTextColor(C_NEON, C_HEADER);
  tft.setTextSize(1);
  if (showSetButton) {
    tft.setCursor(16, 16);
    tft.print("SET");
  } else {
    tft.setCursor(22, 16);
    tft.print("<");
  }

  int tw = strlen(title) * 12;
  tft.setTextColor(TFT_WHITE, C_HEADER);
  tft.setTextSize(2);
  tft.setCursor((240 - tw) / 2, 6);
  tft.print(title);

  String dispRoom = cfgRoomName;
  if (dispRoom.length() > 22) dispRoom = dispRoom.substring(0, 22);
  tft.setTextColor(C_NEON, C_HEADER);
  tft.setTextSize(1);
  int rw = dispRoom.length() * 6;
  tft.setCursor((240 - rw) / 2, 30);
  tft.print(dispRoom);
}

void drawPortalScreen() {
  tft.fillScreen(C_HEADER);
  tft.setTextColor(C_NEON, C_HEADER);
  tft.setTextSize(2);
  tft.setCursor(28, 36);
  tft.print("SETUP PORTAL");

  tft.fillRect(14, 76, 212, 200, C_CARD);
  tft.drawRect(14, 76, 212, 200, C_NEON);

  tft.setTextColor(C_TEXT, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(24, 92);
  tft.print("1. Hubungkan HP ke WiFi:");
  tft.setTextColor(C_HEADER, C_CARD);
  tft.setCursor(24, 110);
  tft.print(AP_PORTAL_SSID);

  tft.setTextColor(C_TEXT, C_CARD);
  tft.setCursor(24, 134);
  tft.print("Password: " AP_PORTAL_PASS);

  tft.setCursor(24, 160);
  tft.print("2. Buka browser ke:");
  tft.setTextColor(TFT_BLUE, C_CARD);
  tft.setCursor(24, 178);
  tft.print("http://192.168.4.1");

  tft.setTextColor(C_GRAY, C_CARD);
  tft.setCursor(24, 210);
  tft.print("Isi WiFi, Server URL,");
  tft.setCursor(24, 226);
  tft.print("API Key & Kode Ruangan.");
  tft.setCursor(24, 248);
  tft.print("Timeout otomatis: 3 menit");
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

  cfgServerUrl.toCharArray(bufServer, sizeof(bufServer));
  cfgApiKey.toCharArray(bufKey, sizeof(bufKey));
  cfgRoomCode.toCharArray(bufCode, sizeof(bufCode));
  cfgRoomName.toCharArray(bufName, sizeof(bufName));

  WiFiManagerParameter pServer("server", "Server Ingest URL", bufServer, sizeof(bufServer) - 1);
  WiFiManagerParameter pKey("apikey", "Device API Key", bufKey, sizeof(bufKey) - 1);
  WiFiManagerParameter pCode("roomcode", "Kode Ruangan (unik)", bufCode, sizeof(bufCode) - 1);
  WiFiManagerParameter pName("roomname", "Nama Ruangan (tampil di LCD)", bufName, sizeof(bufName) - 1);

  wm.addParameter(&pServer);
  wm.addParameter(&pKey);
  wm.addParameter(&pCode);
  wm.addParameter(&pName);

  drawPortalScreen();
  bool connected = wm.startConfigPortal(AP_PORTAL_SSID, AP_PORTAL_PASS);

  if (shouldSavePortal) {
    cfgServerUrl = String(pServer.getValue());
    cfgApiKey    = String(pKey.getValue());
    cfgRoomCode  = String(pCode.getValue());
    cfgRoomName  = String(pName.getValue());
    cfgServerUrl.trim();
    cfgApiKey.trim();
    cfgRoomCode.trim();
    cfgRoomName.trim();
    saveNetworkConfig();
  }

  if (!connected) {
    WiFi.mode(WIFI_STA);
    if (wm.getWiFiIsSaved()) WiFi.begin();
  }

  currentPage = PAGE_MAIN;
  redrawUI = true;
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
// UPLOAD DATA KE SERVER (HTTP POST JSON)
// =====================================================
float suhuTerkalibrasi() { return suhu_raw + offset_suhu; }
float humiTerkalibrasi() { return constrain(humi_raw + offset_humi, 0.0f, 100.0f); }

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
  s.tr = (int16_t)lroundf(suhu_raw * 100);
  s.hr = (int16_t)lroundf(humi_raw * 100);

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
    serverOk = false;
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
  doc["variant"]   = "esp32_touch";
  doc["sensor"]    = SENSOR_LABEL;
  doc["rssi"]      = WiFi.RSSI();
  doc["firmware"]  = FIRMWARE_VERSION;
  if (sensorFault) {
    doc["sensor_error"] = true;
  } else {
    doc["temperature"] = bulat2(suhuTerkalibrasi());
    doc["humidity"]    = bulat2(humiTerkalibrasi());
    doc["temp_raw"]    = bulat2(suhu_raw);
    doc["humi_raw"]    = bulat2(humi_raw);
    doc["offset_temp"] = offset_suhu;
    doc["offset_humi"] = offset_humi;
  }

  String payload, resp;
  serializeJson(doc, payload);
  int code = postJson(payload, resp);
  if (code != 200) {
    Serial.printf("[UPLOAD GAGAL] HTTP %d\n", code);
    serverOk = false;
    bufferReading();
    return;
  }
  StaticJsonDocument<768> resDoc;
  serverOk = deserializeJson(resDoc, resp) == DeserializationError::Ok && resDoc["ok"] == true;
  if (!serverOk) return;
  if (resDoc.containsKey("thresholds")) {
    threshTempMin = resDoc["thresholds"]["temp_min"] | threshTempMin;
    threshTempMax = resDoc["thresholds"]["temp_max"] | threshTempMax;
    threshHumiMin = resDoc["thresholds"]["humi_min"] | threshHumiMin;
    threshHumiMax = resDoc["thresholds"]["humi_max"] | threshHumiMax;
  }
  if (resDoc.containsKey("room_name")) {
    String srvName = resDoc["room_name"].as<String>();
    if (srvName.length() > 0 && srvName != cfgRoomName) {
      cfgRoomName = srvName;
      saveNetworkConfig();
      if (currentPage == PAGE_MAIN) redrawUI = true;
    }
  }
  inOutage = false;
  flushBacklog();
}

// =====================================================
// RENDER HALAMAN
// =====================================================
void drawMainUI() {
  tft.fillScreen(C_BG);
  drawHeader("MONITOR SUHU", true);

  tft.fillRect(8, CARD_TEMP_Y, 224, CARD_TEMP_H, C_CARD);
  tft.drawRect(8, CARD_TEMP_Y, 224, CARD_TEMP_H, C_BORDER);
  tft.drawFastHLine(8, TEMP_BAR_Y - 6, 224, C_BORDER);

  tft.setTextColor(C_GRAY, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(18, TEMP_LBL_Y);
  tft.print("SUHU RUANG (C)");
  tft.setCursor(18, TEMP_STAT_Y + 2);
  tft.print("STATUS");

  tft.fillRect(8, CARD_HUMI_Y, 224, CARD_HUMI_H, C_CARD);
  tft.drawRect(8, CARD_HUMI_Y, 224, CARD_HUMI_H, C_BORDER);
  tft.drawFastVLine(128, CARD_HUMI_Y + 10, CARD_HUMI_H - 20, C_BORDER);

  tft.setTextColor(C_GRAY, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(18, CARD_HUMI_Y + 12);
  tft.print("KELEMBABAN (%)");
  tft.setCursor(138, CARD_HUMI_Y + 12);
  tft.print("STATUS SERVER");
}

void updateMainValue() {
  bool wifiUp = (WiFi.status() == WL_CONNECTED);
  bool online = wifiUp && serverOk && sensorValid;

  static bool blink = false;
  blink = !blink;
  tft.fillCircle(222, 14, 4, online ? (blink ? TFT_GREEN : C_HEADER) : TFT_RED);
  tft.drawCircle(222, 14, 6, online ? TFT_GREEN : TFT_RED);

  // Jam di header kanan bawah
  tft.fillRect(170, 28, 62, 10, C_HEADER);
  tft.setTextColor(TFT_WHITE, C_HEADER);
  tft.setTextSize(1);
  tft.setCursor(176, 30);
  tft.print(getWaktu());

  if (!sensorValid) {
    tft.fillRect(18, TEMP_NUM_Y, 204, 52, C_CARD);
    tft.setTextColor(TFT_RED, C_CARD);
    tft.setTextSize(2);
    tft.setCursor(44, TEMP_NUM_Y + 16);
    tft.print("SENSOR ERROR");
    return;
  }

  float suhu = suhuTerkalibrasi();
  float humi = humiTerkalibrasi();

  uint16_t suhuColor = getTempColor(suhu);
  uint16_t humiColor = getHumiColor(humi);

  // Angka suhu utama
  tft.fillRect(18, TEMP_NUM_Y, 204, 52, C_CARD);
  String ts = String(suhu, 1);
  int numW = ts.length() * 36;
  int startX = (240 - numW - 20) / 2;

  tft.setTextColor(suhuColor, C_CARD);
  tft.setTextSize(6);
  tft.setCursor(startX, TEMP_NUM_Y);
  tft.print(ts);

  tft.setTextSize(2);
  tft.setCursor(startX + numW + 2, TEMP_NUM_Y + 22);
  tft.print(" C");

  // Progress bar suhu
  tft.fillRect(20, TEMP_BAR_Y, 200, 12, C_BARBG);
  tft.drawRect(20, TEMP_BAR_Y, 200, 12, C_BORDER);
  int barW = map((int)(suhu * 10), 150, 400, 0, 196);
  barW = constrain(barW, 0, 196);
  tft.fillRect(22, TEMP_BAR_Y + 2, barW, 8, suhuColor);

  // Status suhu
  tft.fillRect(78, TEMP_STAT_Y, 140, 14, C_CARD);
  tft.setTextColor(suhuColor, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(82, TEMP_STAT_Y + 2);
  tft.print(getStatusTemp(suhu));

  // Kelembaban
  tft.fillRect(18, CARD_HUMI_Y + 36, 102, 40, C_CARD);
  tft.setTextColor(humiColor, C_CARD);
  tft.setTextSize(3);
  tft.setCursor(18, CARD_HUMI_Y + 40);
  tft.print(String(humi, 1) + "%");

  tft.fillRect(18, CARD_HUMI_Y + 82, 102, 14, C_CARD);
  tft.setTextColor(humiColor, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(18, CARD_HUMI_Y + 84);
  tft.print(getStatusHumi(humi));

  // Status koneksi & server
  tft.fillRect(136, CARD_HUMI_Y + 34, 90, 72, C_CARD);
  tft.fillCircle(148, CARD_HUMI_Y + 50, 5, online ? TFT_GREEN : (wifiUp ? TFT_ORANGE : TFT_RED));
  tft.setTextColor(online ? TFT_GREEN : (wifiUp ? TFT_ORANGE : TFT_RED), C_CARD);
  tft.setTextSize(1);
  tft.setCursor(158, CARD_HUMI_Y + 46);
  tft.print(online ? "ONLINE " : (wifiUp ? "NO SRV " : "NO WIFI"));

  tft.setTextColor(C_GRAY, C_CARD);
  tft.setCursor(140, CARD_HUMI_Y + 68);
  tft.print(SENSOR_LABEL);
  tft.setCursor(140, CARD_HUMI_Y + 84);
  if (wifiUp) {
    tft.print(String(WiFi.RSSI()) + " dBm");
  } else {
    tft.print("CEK WIFI");
  }
}

void drawMenu() {
  tft.fillScreen(C_BG);
  drawHeader("MENU UTAMA", false);

  tft.fillRect(8, 54, 224, 256, C_CARD);
  tft.drawRect(8, 54, 224, 256, C_BORDER);

  tft.setTextColor(C_GRAY, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(16, 66);
  tft.print("Pilih menu pengaturan:");

  drawBtn(MENU_BTN_X, MENU_KAL_Y, MENU_BTN_W, MENU_BTN_H, "KALIBRASI", C_HEADER);
  drawBtn(MENU_BTN_X, MENU_WIFI_Y, MENU_BTN_W, MENU_BTN_H, "SETUP WIFI", TFT_DARKGREEN);
  drawBtn(MENU_BTN_X, MENU_LIC_Y, MENU_BTN_W, MENU_BTN_H, "INFO & LISENSI", TFT_BLUE);
}

void drawSetting() {
  tft.fillScreen(C_BG);
  drawHeader("KALIBRASI", false);

  tft.fillRect(8, 54, 224, 90, C_CARD);
  tft.drawRect(8, 54, 224, 90, C_BORDER);
  tft.setTextColor(C_GRAY, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(18, 64);
  tft.print("OFFSET KALIBRASI SUHU (C)");

  drawBtn(16, 86, 48, 46, "-", TFT_RED);
  drawBtn(176, 86, 48, 46, "+", TFT_GREEN);

  tft.fillRect(68, 86, 104, 46, C_CARD);
  tft.setTextColor(C_TEXT, C_CARD);
  tft.setTextSize(3);
  String tsv = (edit_suhu >= 0 ? "+" : "") + String(edit_suhu, 1);
  tft.setCursor(68 + (104 - (int)tsv.length() * 18) / 2, 99);
  tft.print(tsv);

  tft.fillRect(8, 152, 224, 90, C_CARD);
  tft.drawRect(8, 152, 224, 90, C_BORDER);
  tft.setTextColor(C_GRAY, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(18, 162);
  tft.print("OFFSET KELEMBABAN (%)");

  drawBtn(16, 184, 48, 46, "-", TFT_RED);
  drawBtn(176, 184, 48, 46, "+", TFT_GREEN);

  tft.fillRect(68, 184, 104, 46, C_CARD);
  tft.setTextColor(C_TEXT, C_CARD);
  tft.setTextSize(3);
  String hsv = (edit_humi >= 0 ? "+" : "") + String(edit_humi, 1);
  tft.setCursor(68 + (104 - (int)hsv.length() * 18) / 2, 197);
  tft.print(hsv);

  drawBtn(8, 258, 108, 48, "SIMPAN", TFT_GREEN);
  drawBtn(124, 258, 108, 48, "KEMBALI", TFT_ORANGE);
}

void drawLicense() {
  tft.fillScreen(C_BG);
  drawHeader("INFO SISTEM", false);

  tft.fillRect(8, 54, 224, 256, C_CARD);
  tft.drawRect(8, 54, 224, 256, C_BORDER);

  tft.setTextColor(C_TEXT, C_CARD);
  tft.setTextSize(1);
  tft.setCursor(16, 68);  tft.print("ThermoGuard IoT (Standalone)");
  tft.setCursor(16, 84);  tft.print("Firmware : " FIRMWARE_VERSION);
  tft.setCursor(16, 100); tft.print("Sensor   : "); tft.print(SENSOR_LABEL);
  tft.setCursor(16, 116); tft.print("Kode     : "); tft.print(cfgRoomCode);

  tft.setTextColor(C_GRAY, C_CARD);
  tft.setCursor(16, 140); tft.print("WiFi IP  : ");
  tft.print(WiFi.status() == WL_CONNECTED ? WiFi.localIP().toString() : "Offline");

  tft.setCursor(16, 156); tft.print("RSSI     : ");
  tft.print(WiFi.status() == WL_CONNECTED ? String(WiFi.RSSI()) + " dBm" : "-");

  tft.setCursor(16, 180); tft.print("Batas Suhu : " + String(threshTempMin, 1) + "-" + String(threshTempMax, 1) + " C");
  tft.setCursor(16, 196); tft.print("Batas Lemb : " + String(threshHumiMin, 0) + "-" + String(threshHumiMax, 0) + " %");

  tft.setCursor(16, 224); tft.print("Library: TFT_eSPI, XPT2046,");
  tft.setCursor(16, 238); tft.print("WiFiManager, ArduinoJson");

  tft.setCursor(16, 272); tft.print("Tekan < di kiri atas utk kembali");
}

// =====================================================
// TOUCH HANDLER
// =====================================================
void handleTouch() {
  if (!touch.touched()) return;
  if (millis() - lastTouch < 120) return;
  lastTouch = millis();

  int x, y;
  getTouchXY(x, y);
  bool tapHeaderLeft = (x <= 72 && y <= 56);

  if (currentPage == PAGE_MAIN) {
    if (tapHeaderLeft) {
      currentPage = PAGE_MENU;
      redrawUI = true;
    }
    return;
  }

  if (tapHeaderLeft) {
    currentPage = (currentPage == PAGE_MENU) ? PAGE_MAIN : PAGE_MENU;
    redrawUI = true;
    return;
  }

  if (currentPage == PAGE_MENU) {
    if (x >= 12 && x <= 228 && y >= MENU_KAL_Y - 4 && y <= MENU_KAL_Y + MENU_BTN_H + 4) {
      edit_suhu = offset_suhu;
      edit_humi = offset_humi;
      currentPage = PAGE_SETTING;
      redrawUI = true;
    } else if (x >= 12 && x <= 228 && y >= MENU_WIFI_Y - 4 && y <= MENU_WIFI_Y + MENU_BTN_H + 4) {
      startWiFiPortal();
    } else if (x >= 12 && x <= 228 && y >= MENU_LIC_Y - 4 && y <= MENU_LIC_Y + MENU_BTN_H + 4) {
      currentPage = PAGE_LICENSE;
      redrawUI = true;
    }
    return;
  }

  if (currentPage == PAGE_SETTING) {
    if (x >= 16 && x <= 64 && y >= 86 && y <= 132) {
      edit_suhu -= 0.5f;
      redrawUI = true;
    } else if (x >= 176 && x <= 224 && y >= 86 && y <= 132) {
      edit_suhu += 0.5f;
      redrawUI = true;
    } else if (x >= 16 && x <= 64 && y >= 184 && y <= 230) {
      edit_humi -= 0.5f;
      redrawUI = true;
    } else if (x >= 176 && x <= 224 && y >= 184 && y <= 230) {
      edit_humi += 0.5f;
      redrawUI = true;
    } else if (x >= 8 && x <= 116 && y >= 258 && y <= 306) {
      saveCalib();
      saveSuccess = true;
      saveTime = millis();
      redrawUI = true;
    } else if (x >= 118 && x <= 236 && y >= 252 && y <= 312) {
      currentPage = PAGE_MENU;
      redrawUI = true;
    }
  }
}

// =====================================================
// SETUP & LOOP
// =====================================================
void setup() {
  Serial.begin(115200);

  pinMode(TFT_BACKLIGHT, OUTPUT);
  digitalWrite(TFT_BACKLIGHT, HIGH);

  tft.init();
  tft.setRotation(0);

  touchSPI.begin(TOUCH_CLK, TOUCH_MISO, TOUCH_MOSI, TOUCH_CS);
  touch.begin(touchSPI);
  touch.setRotation(1);

  loadConfig();
  initSensor();

  // Splash Screen
  tft.fillScreen(C_BG);
  tft.setTextColor(C_HEADER, C_BG);
  tft.setTextSize(2);
  tft.setCursor(28, 100);
  tft.print("THERMOGUARD");
  tft.setTextColor(C_TEXT, C_BG);
  tft.setTextSize(1);
  tft.setCursor(44, 134);
  tft.print("Menghubungkan WiFi...");
  tft.setTextColor(C_GRAY, C_BG);
  tft.setCursor(52, 152);
  tft.print("Sensor: ");
  tft.print(SENSOR_LABEL);

  connectWiFi();
}

void loop() {
  startNtpOnce();
  bacaSensor();
  uploadData();
  handleTouch();

  if (currentPage == PAGE_MAIN && millis() - lastUI > UI_REFRESH_MS) {
    updateMainValue();
    lastUI = millis();
  }

  if (redrawUI) {
    if (currentPage == PAGE_MAIN) {
      drawMainUI();
      updateMainValue();
    } else if (currentPage == PAGE_MENU) {
      drawMenu();
    } else if (currentPage == PAGE_SETTING) {
      drawSetting();
    } else {
      drawLicense();
    }
    redrawUI = false;
  }

  if (saveSuccess && currentPage == PAGE_SETTING) {
    if (millis() - saveTime < 700) {
      tft.fillRect(45, 48, 150, 18, TFT_GREEN);
      tft.setTextColor(TFT_BLACK, TFT_GREEN);
      tft.setTextSize(1);
      tft.setCursor(76, 53);
      tft.print("TERSIMPAN!");
    } else {
      saveSuccess = false;
      redrawUI = true;
    }
  }
}
