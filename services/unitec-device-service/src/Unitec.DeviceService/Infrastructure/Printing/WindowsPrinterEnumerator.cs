using System.Drawing.Printing;
using System.Runtime.InteropServices;
using Microsoft.Win32;
using Unitec.DeviceService.Domain.Dtos;

namespace Unitec.DeviceService.Infrastructure.Printing;

/// <summary>
/// Lista impressoras instaladas no Windows sem filtrar por nome, marca, modelo ou porta.
/// Usa várias fontes porque o serviço roda em Session 0 e InstalledPrinters às vezes vem vazio.
/// </summary>
public sealed class WindowsPrinterEnumerator
{
    private const int PrinterEnumLocal = 0x00000002;
    private const int PrinterEnumConnections = 0x00000004;
    private const int ErrorInsufficientBuffer = 122;

    public IReadOnlyList<PrinterInfoDto> List()
    {
        var byName = new Dictionary<string, PrinterInfoDto>(StringComparer.OrdinalIgnoreCase);
        string? defaultName = null;

        try
        {
            defaultName = new PrinterSettings().PrinterName;
        }
        catch
        {
            // ignore
        }

        foreach (var info in FromInstalledPrinters(defaultName))
        {
            Upsert(byName, info);
        }

        foreach (var info in FromEnumPrinters(defaultName))
        {
            Upsert(byName, info);
        }

        foreach (var info in FromRegistry(defaultName))
        {
            Upsert(byName, info);
        }

        return byName.Values
            .OrderByDescending(p => p.IsDefault)
            .ThenBy(p => p.Name, StringComparer.OrdinalIgnoreCase)
            .ToList();
    }

    private static void Upsert(IDictionary<string, PrinterInfoDto> byName, PrinterInfoDto info)
    {
        if (string.IsNullOrWhiteSpace(info.Name))
        {
            return;
        }

        var key = info.Name.Trim();
        if (byName.TryGetValue(key, out var existing))
        {
            byName[key] = existing with
            {
                IsDefault = existing.IsDefault || info.IsDefault,
                Status = existing.Status ?? info.Status,
                PortName = string.IsNullOrWhiteSpace(existing.PortName) ? info.PortName : existing.PortName,
            };
            return;
        }

        byName[key] = info with { Name = key };
    }

    private static IEnumerable<PrinterInfoDto> FromInstalledPrinters(string? defaultName)
    {
        string[] names;
        try
        {
            names = PrinterSettings.InstalledPrinters.Cast<string>().ToArray();
        }
        catch
        {
            yield break;
        }

        foreach (var raw in names)
        {
            var name = (raw ?? string.Empty).Trim();
            if (name.Length == 0)
            {
                continue;
            }

            yield return new PrinterInfoDto(
                Name: name,
                IsDefault: string.Equals(name, defaultName, StringComparison.OrdinalIgnoreCase),
                Status: null,
                PortName: null);
        }
    }

    private static IEnumerable<PrinterInfoDto> FromEnumPrinters(string? defaultName)
    {
        // Level 4: só nome — estável sob serviço Windows (Session 0).
        const int flags = PrinterEnumLocal | PrinterEnumConnections;
        uint needed = 0;
        uint returned = 0;

        if (EnumPrinters(flags, null, 4, IntPtr.Zero, 0, ref needed, ref returned)
            || Marshal.GetLastWin32Error() != ErrorInsufficientBuffer
            || needed == 0)
        {
            yield break;
        }

        var buffer = Marshal.AllocHGlobal((int)needed);
        try
        {
            if (!EnumPrinters(flags, null, 4, buffer, needed, ref needed, ref returned) || returned == 0)
            {
                yield break;
            }

            var stride = Marshal.SizeOf<PRINTER_INFO_4>();
            for (var i = 0; i < returned; i++)
            {
                var info = Marshal.PtrToStructure<PRINTER_INFO_4>(IntPtr.Add(buffer, i * stride));
                var name = (info.pPrinterName ?? string.Empty).Trim();
                if (name.Length == 0)
                {
                    continue;
                }

                yield return new PrinterInfoDto(
                    Name: name,
                    IsDefault: string.Equals(name, defaultName, StringComparison.OrdinalIgnoreCase),
                    Status: null,
                    PortName: null);
            }
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    private static IEnumerable<PrinterInfoDto> FromRegistry(string? defaultName)
    {
        const string path = @"SOFTWARE\Microsoft\Windows NT\CurrentVersion\Print\Printers";

        foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
        {
            RegistryKey? hive = null;
            RegistryKey? root = null;
            try
            {
                hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
                root = hive.OpenSubKey(path);
            }
            catch
            {
                root?.Dispose();
                hive?.Dispose();
                continue;
            }

            if (root is null)
            {
                hive.Dispose();
                continue;
            }

            using (hive)
            using (root)
            {
                string[] subKeys;
                try
                {
                    subKeys = root.GetSubKeyNames();
                }
                catch
                {
                    continue;
                }

                foreach (var sub in subKeys)
                {
                    var name = (sub ?? string.Empty).Trim();
                    if (name.Length == 0)
                    {
                        continue;
                    }

                    string? port = null;
                    try
                    {
                        using var key = root.OpenSubKey(name);
                        port = key?.GetValue("Port") as string;
                    }
                    catch
                    {
                        // ignore
                    }

                    yield return new PrinterInfoDto(
                        Name: name,
                        IsDefault: string.Equals(name, defaultName, StringComparison.OrdinalIgnoreCase),
                        Status: null,
                        PortName: string.IsNullOrWhiteSpace(port) ? null : port.Trim());
                }
            }
        }
    }

    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern bool EnumPrinters(
        int flags,
        string? name,
        uint level,
        IntPtr pPrinterEnum,
        uint cbBuf,
        ref uint pcbNeeded,
        ref uint pcReturned);

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    private struct PRINTER_INFO_4
    {
        public string? pPrinterName;
        public string? pServerName;
        public uint Attributes;
    }
}
