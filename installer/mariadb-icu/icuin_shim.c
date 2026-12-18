/* Shim ICU para MariaDB 11.4.5: exporta simbolos sem sufixo e encaminha para icuin72.dll.
 * Redistribuicao do ICU oficial: LICENSE Unicode/ICU no pacote.
 */
#define WIN32_LEAN_AND_MEAN
#include <windows.h>

static HMODULE g_self = NULL;
static HMODULE g_real = NULL;

static void EnsureReal(void)
{
    wchar_t path[MAX_PATH];
    wchar_t *slash;
    DWORD n;

    if (g_real) {
        return;
    }

    n = GetModuleFileNameW(g_self, path, MAX_PATH);
    if (n == 0 || n >= MAX_PATH) {
        return;
    }

    slash = path + n;
    while (slash > path && slash[-1] != L'\\' && slash[-1] != L'/') {
        slash--;
    }
    *slash = L'\0';
    if (lstrlenW(path) + 12 >= MAX_PATH) {
        return;
    }
    lstrcatW(path, L"icuin72.dll");
    g_real = LoadLibraryExW(path, NULL, LOAD_WITH_ALTERED_SEARCH_PATH);
}

static FARPROC Proc(const char *name)
{
    EnsureReal();
    if (!g_real) {
        return NULL;
    }
    return GetProcAddress(g_real, name);
}

BOOL WINAPI DllMain(HINSTANCE inst, DWORD reason, LPVOID reserved)
{
    (void)reserved;
    if (reason == DLL_PROCESS_ATTACH) {
        g_self = inst;
        DisableThreadLibraryCalls(inst);
    }
    return TRUE;
}

__declspec(dllexport) void ucal_setMillis(void *cal, double date, int *status)
{
    typedef void (*Fn)(void *, double, int *);
    Fn fn = (Fn)Proc("ucal_setMillis_72");
    if (fn) {
        fn(cal, date, status);
    }
}

__declspec(dllexport) int ucal_getDefaultTimeZone(void *result, int resultCapacity, int *ec)
{
    typedef int (*Fn)(void *, int, int *);
    Fn fn = (Fn)Proc("ucal_getDefaultTimeZone_72");
    return fn ? fn(result, resultCapacity, ec) : 0;
}

__declspec(dllexport) void *ucal_openTimeZoneIDEnumeration(int zoneType, const char *region, const int *rawOffset, int *ec)
{
    typedef void *(*Fn)(int, const char *, const int *, int *);
    Fn fn = (Fn)Proc("ucal_openTimeZoneIDEnumeration_72");
    return fn ? fn(zoneType, region, rawOffset, ec) : NULL;
}

__declspec(dllexport) int ucal_get(const void *cal, int field, int *status)
{
    typedef int (*Fn)(const void *, int, int *);
    Fn fn = (Fn)Proc("ucal_get_72");
    return fn ? fn(cal, field, status) : 0;
}

__declspec(dllexport) void ucal_setDefaultTimeZone(const void *zoneID, int *ec)
{
    typedef void (*Fn)(const void *, int *);
    Fn fn = (Fn)Proc("ucal_setDefaultTimeZone_72");
    if (fn) {
        fn(zoneID, ec);
    }
}

__declspec(dllexport) int ucal_getTimeZoneDisplayName(const void *cal, int type, const char *locale, void *result, int resultLength, int *status)
{
    typedef int (*Fn)(const void *, int, const char *, void *, int, int *);
    Fn fn = (Fn)Proc("ucal_getTimeZoneDisplayName_72");
    return fn ? fn(cal, type, locale, result, resultLength, status) : 0;
}

__declspec(dllexport) void ucal_close(void *cal)
{
    typedef void (*Fn)(void *);
    Fn fn = (Fn)Proc("ucal_close_72");
    if (fn) {
        fn(cal);
    }
}

__declspec(dllexport) void *ucal_open(const void *zoneID, int len, const char *locale, int type, int *status)
{
    typedef void *(*Fn)(const void *, int, const char *, int, int *);
    Fn fn = (Fn)Proc("ucal_open_72");
    return fn ? fn(zoneID, len, locale, type, status) : NULL;
}

__declspec(dllexport) int ucal_getDSTSavings(const void *zoneID, int *ec)
{
    typedef int (*Fn)(const void *, int *);
    Fn fn = (Fn)Proc("ucal_getDSTSavings_72");
    return fn ? fn(zoneID, ec) : 0;
}
