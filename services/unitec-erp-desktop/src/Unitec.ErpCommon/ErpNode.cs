using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;

namespace Unitec.ErpCommon;

/// <summary>
/// Papel desta instalacao (servidor ou estacao) e localizacao do banco, lidos do .env.
/// Espelha <c>App\Support\Erp\Node\NodeRole</c> (PHP): UNITEC_NODE_ROLE=servidor|estacao|auto;
/// em "auto" o banco local (loopback / este PC) significa servidor e o banco remoto significa estacao.
/// Nunca lanca excecao: na duvida, assume servidor com banco local (comportamento anterior).
/// </summary>
public static class ErpNode
{
    public const string RoleServer = "servidor";
    public const string RoleStation = "estacao";

    private static readonly object Gate = new();
    private static string? _cachePath;
    private static DateTime _cacheWriteUtc;
    private static Dictionary<string, string> _cache = new(StringComparer.OrdinalIgnoreCase);
    private static readonly Dictionary<string, DateTime> LogThrottle = new();

    public static string Role(string appPath)
    {
        var env = ReadEnv(appPath);
        var configured = Normalize(Get(env, "UNITEC_NODE_ROLE"));
        if (configured is not null)
        {
            return configured;
        }

        return HostIsLocal(DatabaseHost(appPath)) ? RoleServer : RoleStation;
    }

    public static bool IsServer(string appPath) => Role(appPath) == RoleServer;

    public static bool IsStation(string appPath) => Role(appPath) == RoleStation;

    public static string DatabaseHost(string appPath)
    {
        var host = Get(ReadEnv(appPath), "DB_HOST");
        return string.IsNullOrWhiteSpace(host) ? "127.0.0.1" : host.Trim();
    }

    public static int DatabasePort(string appPath)
    {
        return int.TryParse(Get(ReadEnv(appPath), "DB_PORT"), out var p) && p is > 0 and < 65536 ? p : 3306;
    }

    /// <summary>True quando o MariaDB deste ERP roda neste PC (modo embutido tradicional).</summary>
    public static bool UsesLocalDatabase(string appPath) => HostIsLocal(DatabaseHost(appPath));

    /// <summary>Teste TCP simples ao host/porta do banco configurado (local ou remoto).</summary>
    public static bool IsDatabaseReachable(string appPath, int timeoutMs = 1500)
    {
        try
        {
            var host = UsesLocalDatabase(appPath) ? "127.0.0.1" : DatabaseHost(appPath);
            using var client = new TcpClient();
            var task = client.ConnectAsync(host, DatabasePort(appPath));
            return task.Wait(timeoutMs) && client.Connected;
        }
        catch
        {
            return false;
        }
    }

    /// <summary>Evita inundar o log: devolve true no maximo uma vez por intervalo para a mesma chave.</summary>
    public static bool ShouldLog(string key, TimeSpan every)
    {
        lock (Gate)
        {
            var now = DateTime.UtcNow;
            if (LogThrottle.TryGetValue(key, out var last) && now - last < every)
            {
                return false;
            }

            LogThrottle[key] = now;
            return true;
        }
    }

    public static bool HostIsLocal(string? host)
    {
        if (string.IsNullOrWhiteSpace(host))
        {
            return true;
        }

        var h = host.Trim().Trim('[', ']').ToLowerInvariant();
        if (h is "localhost" or "::1" or "0.0.0.0" || h.StartsWith("127.", StringComparison.Ordinal))
        {
            return true;
        }

        try
        {
            var machine = Environment.MachineName.ToLowerInvariant();
            if (h == machine || h.StartsWith(machine + ".", StringComparison.Ordinal))
            {
                return true;
            }

            IPAddress[] addresses;
            if (IPAddress.TryParse(h, out var literal))
            {
                addresses = new[] { literal };
            }
            else
            {
                addresses = Dns.GetHostAddresses(h);
            }

            var mine = new HashSet<IPAddress>();
            foreach (var nic in NetworkInterface.GetAllNetworkInterfaces())
            {
                foreach (var ua in nic.GetIPProperties().UnicastAddresses)
                {
                    mine.Add(ua.Address);
                }
            }

            foreach (var a in addresses)
            {
                if (IPAddress.IsLoopback(a) || mine.Contains(a))
                {
                    return true;
                }
            }
        }
        catch
        {
            // Nome nao resolvido agora: tratar como remoto (nao tentar subir mysqld local por engano).
            return false;
        }

        return false;
    }

    private static string? Normalize(string? value)
    {
        var v = (value ?? string.Empty).Trim().Trim('"', '\'').ToLowerInvariant();
        return v switch
        {
            "servidor" or "server" or "principal" => RoleServer,
            "estacao" or "station" or "cliente" or "terminal" => RoleStation,
            _ => null,
        };
    }

    private static string? Get(Dictionary<string, string> env, string key)
        => env.TryGetValue(key, out var v) ? v : null;

    /// <summary>Le o .env da instalacao (cache por data de modificacao).</summary>
    private static Dictionary<string, string> ReadEnv(string appPath)
    {
        try
        {
            var path = Path.Combine(appPath, ".env");
            if (!File.Exists(path))
            {
                return new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            }

            var write = File.GetLastWriteTimeUtc(path);
            lock (Gate)
            {
                if (string.Equals(_cachePath, path, StringComparison.OrdinalIgnoreCase) && _cacheWriteUtc == write)
                {
                    return _cache;
                }
            }

            var map = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            foreach (var raw in File.ReadLines(path))
            {
                var line = raw.Trim();
                if (line.Length == 0 || line[0] == '#')
                {
                    continue;
                }

                var idx = line.IndexOf('=');
                if (idx <= 0)
                {
                    continue;
                }

                var key = line[..idx].Trim();
                var value = line[(idx + 1)..].Trim();
                if (value.Length >= 2 && (value[0] == '"' || value[0] == '\'') && value[^1] == value[0])
                {
                    value = value[1..^1];
                }
                else
                {
                    var hash = value.IndexOf(" #", StringComparison.Ordinal);
                    if (hash >= 0)
                    {
                        value = value[..hash].Trim();
                    }
                }

                map[key] = value;
            }

            lock (Gate)
            {
                _cachePath = path;
                _cacheWriteUtc = write;
                _cache = map;
            }

            return map;
        }
        catch
        {
            return new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        }
    }
}
