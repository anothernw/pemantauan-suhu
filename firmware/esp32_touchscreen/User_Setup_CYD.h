// ============================================================================
// Referensi User_Setup.h untuk Library TFT_eSPI pada Board CYD (ESP32-2432S028R)
// Salin isi file ini ke: Documents/Arduino/libraries/TFT_eSPI/User_Setup.h
// ============================================================================

#define USER_SETUP_INFO "CYD_ESP32_2432S028R"

// Driver TFT 2.8" CYD (gunakan ILI9341_2_DRIVER untuk board 1-USB;
// jika layar terbalik/blank pada versi 2-USB, ganti ke ST7789_DRIVER)
#define ILI9341_2_DRIVER

#define TFT_WIDTH  240
#define TFT_HEIGHT 320

#define TFT_BL   21
#define TFT_BACKLIGHT_ON HIGH

#define TFT_MISO 12
#define TFT_MOSI 13
#define TFT_SCLK 14
#define TFT_CS   15
#define TFT_DC    2
#define TFT_RST  -1

// Layar memakai HSPI (USE_HSPI_PORT di bawah); touch XPT2046_Touchscreen memakai VSPI,
// jadi TOUCH_CS di TFT_eSPI sengaja dinonaktifkan.

#define LOAD_GLCD
#define LOAD_FONT2
#define LOAD_FONT4
#define LOAD_FONT6
#define LOAD_FONT7
#define LOAD_FONT8
#define LOAD_GFXFF
#define SMOOTH_FONT

#define SPI_FREQUENCY       55000000
#define SPI_READ_FREQUENCY  20000000
#define USE_HSPI_PORT
