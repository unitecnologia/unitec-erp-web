/* Shim ICU para MariaDB 11.4.5: exporta simbolos sem sufixo e encaminha para icuuc72.dll.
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
    lstrcatW(path, L"icuuc72.dll");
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

__declspec(dllexport) const void *uenum_next(void *en, int *resultLength, int *status)
{
    typedef const void *(*Fn)(void *, int *, int *);
    Fn fn = (Fn)Proc("uenum_next_72");
    return fn ? fn(en, resultLength, status) : NULL;
}

__declspec(dllexport) void uenum_close(void *en)
{
    typedef void (*Fn)(void *);
    Fn fn = (Fn)Proc("uenum_close_72");
    if (fn) {
        fn(en);
    }
}

__declspec(dllexport) void *u_uastrncpy(void *dest, const char *src, int n)
{
    typedef void *(*Fn)(void *, const char *, int);
    Fn fn = (Fn)Proc("u_uastrncpy_72");
    return fn ? fn(dest, src, n) : dest;
}

__declspec(dllexport) char *u_austrncpy(char *dest, const void *src, int n)
{
    typedef char *(*Fn)(char *, const void *, int);
    Fn fn = (Fn)Proc("u_austrncpy_72");
    return fn ? fn(dest, src, n) : dest;
}
