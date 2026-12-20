using System;
using System.Collections.Concurrent;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.IO.Compression;
using System.Net;
using System.Net.Sockets;
using System.Security;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using System.Xml;

namespace ServLynxLocalDav
{
    internal sealed class AgentConfig
    {
        public string remote_dav_base = "https://servlynx.lynxems.com.br/dav.php";
        public string login = "";
        public string dav_key = "";
        public string local_secret = "";
        public int port = 18745;
    }

    internal sealed class DirItem
    {
        public string RelPath = "";
        public string Name = "";
        public bool IsDir = false;
        public long Size = 0;
        public long Mtime = 0;
        public string LockToken = "";
        public string LockOwner = "";
        public long LockExpiresAt = 0;
    }

    internal sealed class DirSnapshot
    {
        public string DirPath = "/";
        public DirItem Self = null;
        public Dictionary<string, DirItem> Children = new Dictionary<string, DirItem>(StringComparer.OrdinalIgnoreCase);
        public long QuotaAvail = 0;
        public long QuotaUsed = 0;
        public bool HasQuota = false;
        public DateTime FetchedAtUtc = DateTime.MinValue;
    }

    internal sealed class TempFileEntry
    {
        public string RelPath = "";
        public string LocalFile = "";
        public long Size = 0;
        public long Mtime = 0;
        public string LockToken = "";
        public string LockOwner = "";
    }

    internal sealed class RemoteResponse
    {
        public int StatusCode = 0;
        public WebHeaderCollection Headers = null;
        public byte[] Body = new byte[0];
        public string ErrorText = "";
    }

    internal static class Program
    {
        private static readonly string BaseDir = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "ServLynxDrive"
        );
        private static readonly string ConfigPath = Path.Combine(BaseDir, "agent_config.json");
        private static readonly string BlobDir = Path.Combine(BaseDir, "Cache", "blobs");
        private static readonly string TempDir = Path.Combine(BaseDir, "Cache", "temp");
        private static readonly string LogPath = Path.Combine(BaseDir, "agent.log");

        private static readonly object LogLock = new object();
        private static readonly object ConfigLock = new object();
        private static AgentConfig _config = new AgentConfig();
        private static string _authHeaderValue = "";

        private static readonly ConcurrentDictionary<string, DirSnapshot> DirCache =
            new ConcurrentDictionary<string, DirSnapshot>(StringComparer.OrdinalIgnoreCase);
        private static readonly ConcurrentDictionary<string, object> DirLocks =
            new ConcurrentDictionary<string, object>(StringComparer.OrdinalIgnoreCase);
        private static readonly ConcurrentDictionary<string, object> FileLocks =
            new ConcurrentDictionary<string, object>(StringComparer.OrdinalIgnoreCase);
        private static readonly ConcurrentDictionary<string, object> HydrateLocks =
            new ConcurrentDictionary<string, object>(StringComparer.OrdinalIgnoreCase);
        private static readonly ConcurrentDictionary<string, DateTime> HydratedDirs =
            new ConcurrentDictionary<string, DateTime>(StringComparer.OrdinalIgnoreCase);
        private static readonly ConcurrentDictionary<string, TempFileEntry> TempFiles =
            new ConcurrentDictionary<string, TempFileEntry>(StringComparer.OrdinalIgnoreCase);

        private static readonly string[] WindowsProbes = new string[] {
            "desktop.ini", "autorun.inf", "thumbs.db", "folder.jpg", "folder.gif", ".ds_store"
        };

        private static readonly HashSet<string> CadExts = new HashSet<string>(StringComparer.OrdinalIgnoreCase) {
            "sldasm", "slddrw", "sldprt", "easm", "edrw", "eprt", "step", "stp", "iges", "igs", "dxf", "dwg"
        };

        private static Mutex _instanceMutex = null;

        [STAThread]
        private static void Main(string[] args)
        {
            Directory.CreateDirectory(BaseDir);
            Directory.CreateDirectory(BlobDir);
            Directory.CreateDirectory(TempDir);
            ConfigureTls();
            LoadConfig();

            if (args != null && args.Length > 0 && args[0] == "--wait")
            {
                WaitUntilHealthy(6000);
                return;
            }

            bool createdNew;
            _instanceMutex = new Mutex(true, "Local\\ServLynxLocalDav_Agent_v1_" + (_config.port), out createdNew);
            if (!createdNew)
            {
                return;
            }

            PruneStaleCache(TimeSpan.FromDays(7), 6L * 1024L * 1024L * 1024L);
            ThreadPool.SetMinThreads(64, 64);

            Timer pruneTimer = new Timer(delegate {
                PruneStaleCache(TimeSpan.FromDays(7), 6L * 1024L * 1024L * 1024L);
            }, null, TimeSpan.FromMinutes(30), TimeSpan.FromMinutes(30));

            List<TcpListener> listeners = new List<TcpListener>();
            try
            {
                TcpListener v4 = new TcpListener(IPAddress.Loopback, _config.port);
                v4.Start(64);
                listeners.Add(v4);
            }
            catch (Exception ex)
            {
                Log("Fatal bind 127.0.0.1:" + _config.port + ": " + ex.Message);
                return;
            }

            try
            {
                TcpListener v6 = new TcpListener(IPAddress.IPv6Loopback, _config.port);
                v6.Start(64);
                listeners.Add(v6);
            }
            catch (Exception ex)
            {
                Log("Info IPv6 ::1 skip: " + ex.Message);
            }

            Log("ServLynxLocalDav started on port " + _config.port);

            foreach (TcpListener ln in listeners)
            {
                StartAcceptLoop(ln);
            }

            ManualResetEvent quit = new ManualResetEvent(false);
            GC.KeepAlive(pruneTimer);
            GC.KeepAlive(_instanceMutex);
            quit.WaitOne();
        }

        private static void WaitUntilHealthy(int maxWaitMs)
        {
            DateTime deadline = DateTime.UtcNow.AddMilliseconds(maxWaitMs);
            string url = "http://127.0.0.1:" + _config.port + "/health";
            while (DateTime.UtcNow < deadline)
            {
                try
                {
                    HttpWebRequest req = (HttpWebRequest)WebRequest.Create(url);
                    req.Proxy = null;
                    req.Timeout = 1000;
                    using (HttpWebResponse resp = (HttpWebResponse)req.GetResponse())
                    {
                        if ((int)resp.StatusCode == 200) return;
                    }
                }
                catch { }
                Thread.Sleep(200);
            }
        }

        private static void ConfigureTls()
        {
            try
            {
                ServicePointManager.SecurityProtocol = (SecurityProtocolType)3072 | (SecurityProtocolType)12288;
            }
            catch
            {
                try
                {
                    ServicePointManager.SecurityProtocol = (SecurityProtocolType)3072;
                }
                catch { }
            }
            ServicePointManager.DefaultConnectionLimit = 24;
            ServicePointManager.Expect100Continue = false;
        }

        private static void LoadConfig()
        {
            lock (ConfigLock)
            {
                if (!File.Exists(ConfigPath))
                {
                    throw new InvalidOperationException("Missing agent_config.json");
                }
                string raw = File.ReadAllText(ConfigPath, Encoding.UTF8);
                JavaScriptSerializer ser = new JavaScriptSerializer();
                Dictionary<string, object> d = ser.Deserialize<Dictionary<string, object>>(raw);
                AgentConfig cfg = new AgentConfig();
                if (d.ContainsKey("remote_dav_base") && d["remote_dav_base"] != null)
                    cfg.remote_dav_base = Convert.ToString(d["remote_dav_base"]).TrimEnd('/');
                if (d.ContainsKey("login") && d["login"] != null)
                    cfg.login = Convert.ToString(d["login"]);
                if (d.ContainsKey("dav_key") && d["dav_key"] != null)
                    cfg.dav_key = Convert.ToString(d["dav_key"]);
                if (d.ContainsKey("local_secret") && d["local_secret"] != null)
                    cfg.local_secret = Convert.ToString(d["local_secret"]).Trim('/');
                if (d.ContainsKey("port") && d["port"] != null)
                    cfg.port = Convert.ToInt32(d["port"]);
                _config = cfg;
                string cred = cfg.login + ":" + cfg.dav_key;
                _authHeaderValue = "Basic " + Convert.ToBase64String(Encoding.UTF8.GetBytes(cred));
            }
        }

        private static void StartAcceptLoop(TcpListener listener)
        {
            Task.Factory.StartNew(delegate {
                while (true)
                {
                    TcpClient client = null;
                    try
                    {
                        client = listener.AcceptTcpClient();
                        TcpClient accepted = client;
                        Thread worker = new Thread(delegate () { HandleClientConnection(accepted); });
                        worker.IsBackground = true;
                        worker.Start();
                    }
                    catch
                    {
                        if (client != null) { try { client.Close(); } catch { } }
                        Thread.Sleep(50);
                    }
                }
            }, TaskCreationOptions.LongRunning);
        }

        private static void HandleClientConnection(TcpClient client)
        {
            using (client)
            {
                client.NoDelay = true;
                client.ReceiveTimeout = 60000;
                client.SendTimeout = 120000;
                NetworkStream ns = null;
                try
                {
                    ns = client.GetStream();
                    while (client.Connected)
                    {
                        if (!HandleSingleRequest(ns))
                        {
                            break;
                        }
                    }
                }
                catch
                {
                }
            }
        }

        private static bool HandleSingleRequest(NetworkStream ns)
        {
            byte[] headerBytes = ReadHeaderBlock(ns);
            if (headerBytes == null || headerBytes.Length == 0) return false;

            string headerText = Encoding.UTF8.GetString(headerBytes);
            string[] lines = headerText.Split(new string[] { "\r\n" }, StringSplitOptions.None);
            if (lines.Length == 0) return false;

            string[] reqParts = lines[0].Split(' ');
            if (reqParts.Length < 2) return false;

            string method = reqParts[0].ToUpperInvariant();
            string rawTarget = reqParts[1];
            string proto = reqParts.Length >= 3 ? reqParts[2] : "HTTP/1.1";

            Dictionary<string, string> headers = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            for (int i = 1; i < lines.Length; i++)
            {
                int colon = lines[i].IndexOf(':');
                if (colon > 0)
                {
                    string hk = lines[i].Substring(0, colon).Trim();
                    string hv = lines[i].Substring(colon + 1).Trim();
                    headers[hk] = hv;
                }
            }

            // Security checks: prevent browser CSRF / DNS rebinding
            string origin;
            if (headers.TryGetValue("Origin", out origin) && !string.IsNullOrEmpty(origin))
            {
                SendSimpleResponse(ns, 403, "Forbidden", "text/plain", Encoding.UTF8.GetBytes("Origin rejected"), false);
                return false;
            }
            string hostHdr;
            if (headers.TryGetValue("Host", out hostHdr))
            {
                string hl = hostHdr.ToLowerInvariant();
                if (!hl.StartsWith("localhost") && !hl.StartsWith("127.0.0.1") && !hl.StartsWith("[::1]"))
                {
                    SendSimpleResponse(ns, 403, "Forbidden", "text/plain", Encoding.UTF8.GetBytes("Invalid Host"), false);
                    return false;
                }
            }

            bool keepAlive = !proto.Equals("HTTP/1.0", StringComparison.OrdinalIgnoreCase);
            string connHdr;
            if (headers.TryGetValue("Connection", out connHdr))
            {
                if (connHdr.IndexOf("close", StringComparison.OrdinalIgnoreCase) >= 0) keepAlive = false;
                else if (connHdr.IndexOf("keep-alive", StringComparison.OrdinalIgnoreCase) >= 0) keepAlive = true;
            }

            string expectHdr;
            if (headers.TryGetValue("Expect", out expectHdr) && expectHdr.IndexOf("100-continue", StringComparison.OrdinalIgnoreCase) >= 0)
            {
                byte[] cont = Encoding.ASCII.GetBytes("HTTP/1.1 100 Continue\r\n\r\n");
                ns.Write(cont, 0, cont.Length);
                ns.Flush();
            }

            // Strip query string if any
            int qPos = rawTarget.IndexOf('?');
            string urlPath = qPos >= 0 ? rawTarget.Substring(0, qPos) : rawTarget;

            // Body handling (file-backed for large PUTs)
            string bodyTempFile = null;
            byte[] bodyMem = null;
            try
            {
                long contentLen = -1;
                string clStr;
                if (headers.TryGetValue("Content-Length", out clStr))
                {
                    long.TryParse(clStr, out contentLen);
                }
                string teStr;
                bool isChunked = headers.TryGetValue("Transfer-Encoding", out teStr) &&
                                 teStr.IndexOf("chunked", StringComparison.OrdinalIgnoreCase) >= 0;

                if (isChunked)
                {
                    bodyTempFile = Path.Combine(TempDir, "req_" + Guid.NewGuid().ToString("N") + ".tmp");
                    ReadChunkedBodyToFile(ns, bodyTempFile);
                }
                else if (contentLen > 0)
                {
                    if (contentLen <= 256 * 1024)
                    {
                        bodyMem = ReadExactBytes(ns, (int)contentLen);
                    }
                    else
                    {
                        bodyTempFile = Path.Combine(TempDir, "req_" + Guid.NewGuid().ToString("N") + ".tmp");
                        ReadExactToFile(ns, contentLen, bodyTempFile);
                    }
                }

                if (urlPath.Equals("/health", StringComparison.Ordinal))
                {
                    byte[] hjson = Encoding.UTF8.GetBytes("{\"ok\":true,\"service\":\"ServLynxLocalDav\",\"port\":" + _config.port + "}");
                    SendSimpleResponse(ns, 200, "OK", "application/json; charset=utf-8", hjson, keepAlive);
                    return keepAlive;
                }

                if (method == "OPTIONS")
                {
                    SendOptions(ns, keepAlive);
                    return keepAlive;
                }

                string relPath;
                if (!TryExtractRelPath(urlPath, out relPath))
                {
                    SendSimpleResponse(ns, 404, "Not Found", "text/plain; charset=utf-8", Encoding.UTF8.GetBytes("Not found"), keepAlive);
                    return keepAlive;
                }

                DispatchDav(ns, method, relPath, headers, bodyMem, bodyTempFile, keepAlive);
                return keepAlive;
            }
            catch (Exception ex)
            {
                Log("Req error " + method + " " + urlPath + ": " + ex.Message);
                try
                {
                    SendSimpleResponse(ns, 502, "Bad Gateway", "text/plain; charset=utf-8", Encoding.UTF8.GetBytes("Local agent error"), false);
                }
                catch { }
                return false;
            }
            finally
            {
                if (bodyTempFile != null && File.Exists(bodyTempFile))
                {
                    try { File.Delete(bodyTempFile); } catch { }
                }
            }
        }

        private static bool TryExtractRelPath(string urlPath, out string relPath)
        {
            relPath = "/";
            string expectedPrefix = "/" + _config.local_secret + "/dav";
            if (!urlPath.StartsWith(expectedPrefix, StringComparison.Ordinal))
            {
                return false;
            }
            string tail = urlPath.Substring(expectedPrefix.Length);
            if (tail.Length > 0 && tail[0] != '/')
            {
                return false;
            }
            if (string.IsNullOrEmpty(tail)) tail = "/";
            string decoded = Uri.UnescapeDataString(tail);
            relPath = NormalizeRelPath(decoded);
            return true;
        }

        private static string NormalizeRelPath(string p)
        {
            if (string.IsNullOrEmpty(p)) return "/";
            string s = p.Replace('\\', '/');
            while (s.IndexOf("//", StringComparison.Ordinal) >= 0) s = s.Replace("//", "/");
            string[] rawParts = s.Split(new char[] { '/' }, StringSplitOptions.RemoveEmptyEntries);
            List<string> clean = new List<string>();
            foreach (string part in rawParts)
            {
                if (part == "." || part == "..") continue;
                clean.Add(part);
            }
            return clean.Count == 0 ? "/" : "/" + string.Join("/", clean.ToArray());
        }

        private static string GetParentPath(string relPath)
        {
            string n = NormalizeRelPath(relPath);
            if (n == "/") return "/";
            int idx = n.LastIndexOf('/');
            return idx <= 0 ? "/" : n.Substring(0, idx);
        }

        private static string GetBaseName(string relPath)
        {
            string n = NormalizeRelPath(relPath);
            if (n == "/") return "";
            int idx = n.LastIndexOf('/');
            return idx >= 0 ? n.Substring(idx + 1) : n;
        }

        private static bool IsWindowsProbe(string relPath)
        {
            string b = GetBaseName(relPath).ToLowerInvariant();
            for (int i = 0; i < WindowsProbes.Length; i++)
            {
                if (b == WindowsProbes[i]) return true;
            }
            return false;
        }

        private static bool IsTransientTemp(string relPath)
        {
            string b = GetBaseName(relPath).ToLowerInvariant();
            if (b.Length == 0) return false;
            return b.StartsWith("~$") || b.StartsWith("~wrl") || b.EndsWith(".tmp") || b.EndsWith(".lck");
        }

        private static bool IsCadFileName(string name)
        {
            string ext = Path.GetExtension(name ?? "").TrimStart('.');
            return !string.IsNullOrEmpty(ext) && CadExts.Contains(ext);
        }

        private static string Md5Hex(string input)
        {
            using (MD5 md5 = MD5.Create())
            {
                byte[] b = md5.ComputeHash(Encoding.UTF8.GetBytes(input));
                StringBuilder sb = new StringBuilder(32);
                for (int i = 0; i < b.Length; i++) sb.Append(b[i].ToString("x2"));
                return sb.ToString();
            }
        }

        private static string LocalHrefFor(string relPath, bool isDir)
        {
            string prefix = "/" + _config.local_secret + "/dav";
            string n = NormalizeRelPath(relPath);
            if (n == "/") return prefix + "/";
            string[] segs = n.TrimStart('/').Split('/');
            StringBuilder sb = new StringBuilder(prefix);
            for (int i = 0; i < segs.Length; i++)
            {
                sb.Append('/');
                sb.Append(Uri.EscapeDataString(segs[i]));
            }
            if (isDir) sb.Append('/');
            return sb.ToString();
        }

        private static string RemoteUrlFor(string relPath, string query)
        {
            string n = NormalizeRelPath(relPath);
            StringBuilder sb = new StringBuilder(_config.remote_dav_base);
            if (n == "/")
            {
                sb.Append('/');
            }
            else
            {
                string[] segs = n.TrimStart('/').Split('/');
                for (int i = 0; i < segs.Length; i++)
                {
                    sb.Append('/');
                    sb.Append(Uri.EscapeDataString(segs[i]));
                }
            }
            if (!string.IsNullOrEmpty(query))
            {
                sb.Append(query);
            }
            return sb.ToString();
        }

        private static void DispatchDav(NetworkStream ns, string method, string relPath, Dictionary<string, string> headers, byte[] bodyMem, string bodyTempFile, bool keepAlive)
        {
            if ((method == "PROPFIND" || method == "GET" || method == "HEAD") && IsWindowsProbe(relPath))
            {
                SendSimpleResponse(ns, 404, "Not Found", "text/plain", Encoding.UTF8.GetBytes("Not found"), keepAlive);
                return;
            }

            if (method == "PROPFIND")
            {
                HandlePropfind(ns, relPath, headers, keepAlive);
                return;
            }
            if (method == "GET" || method == "HEAD")
            {
                HandleGetOrHead(ns, method == "HEAD", relPath, headers, keepAlive);
                return;
            }
            if (method == "PUT")
            {
                HandlePut(ns, relPath, headers, bodyMem, bodyTempFile, keepAlive);
                return;
            }
            if (method == "MKCOL")
            {
                HandleMkcol(ns, relPath, keepAlive);
                return;
            }
            if (method == "DELETE")
            {
                HandleDelete(ns, relPath, headers, keepAlive);
                return;
            }
            if (method == "MOVE" || method == "COPY")
            {
                HandleMoveOrCopy(ns, method, relPath, headers, keepAlive);
                return;
            }
            if (method == "LOCK")
            {
                HandleLock(ns, relPath, headers, keepAlive);
                return;
            }
            if (method == "UNLOCK")
            {
                HandleUnlock(ns, relPath, headers, keepAlive);
                return;
            }
            if (method == "PROPPATCH")
            {
                string href = SecurityElement.Escape(LocalHrefFor(relPath, false));
                string xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" +
                             "<D:multistatus xmlns:D=\"DAV:\">\n" +
                             "  <D:response><D:href>" + href + "</D:href><D:propstat><D:prop/><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>\n" +
                             "</D:multistatus>\n";
                SendSimpleResponse(ns, 207, "Multi-Status", "application/xml; charset=utf-8", Encoding.UTF8.GetBytes(xml), keepAlive);
                return;
            }

            SendSimpleResponse(ns, 405, "Method Not Allowed", "text/plain", Encoding.UTF8.GetBytes("Method Not Allowed"), keepAlive);
        }

        private static readonly ConcurrentDictionary<string, byte> DirRefreshing =
            new ConcurrentDictionary<string, byte>(StringComparer.OrdinalIgnoreCase);

        private static DirSnapshot FetchRemoteSnapshot(string norm)
        {
            RemoteResponse rr = CallRemote("PROPFIND", RemoteUrlFor(norm, null), new Dictionary<string, string> {
                { "Depth", "1" }
            }, null, null, 25000);
            if (rr.StatusCode == 207)
            {
                DirSnapshot parsed = ParsePropfindXml(norm, Encoding.UTF8.GetString(rr.Body));
                if (parsed != null)
                {
                    DirCache[norm] = parsed;
                    return parsed;
                }
            }
            DirSnapshot old;
            if (DirCache.TryGetValue(norm, out old))
            {
                // Falhou: reaproveita a listagem anterior e so tenta de novo em ~15s
                old.FetchedAtUtc = DateTime.UtcNow.AddSeconds(-15);
                return old;
            }
            return null;
        }

        private static DirSnapshot GetDirSnapshot(string dirPath, bool forceRefresh)
        {
            string norm = NormalizeRelPath(dirPath);
            DirSnapshot snap;
            if (!forceRefresh && DirCache.TryGetValue(norm, out snap))
            {
                if ((DateTime.UtcNow - snap.FetchedAtUtc).TotalSeconds <= 30)
                {
                    return snap;
                }
                // Listagem vencida: entrega a atual na hora e atualiza em segundo plano
                if (DirRefreshing.TryAdd(norm, 0))
                {
                    ThreadPool.QueueUserWorkItem(delegate {
                        try
                        {
                            object bgLock = DirLocks.GetOrAdd(norm, delegate { return new object(); });
                            lock (bgLock) { FetchRemoteSnapshot(norm); }
                        }
                        catch { }
                        finally
                        {
                            byte ignored;
                            DirRefreshing.TryRemove(norm, out ignored);
                        }
                    });
                }
                return snap;
            }
            object dLock = DirLocks.GetOrAdd(norm, delegate { return new object(); });
            lock (dLock)
            {
                if (!forceRefresh && DirCache.TryGetValue(norm, out snap))
                {
                    return snap;
                }
                return FetchRemoteSnapshot(norm);
            }
        }

        private static DirItem ResolveEntry(string relPath, out string canonicalPath, out bool isTransientLocal)
        {
            string norm = NormalizeRelPath(relPath);
            canonicalPath = norm;
            isTransientLocal = false;

            TempFileEntry tfe;
            if (IsTransientTemp(norm) && TempFiles.TryGetValue(norm, out tfe) && File.Exists(tfe.LocalFile))
            {
                isTransientLocal = true;
                return new DirItem {
                    RelPath = tfe.RelPath,
                    Name = GetBaseName(tfe.RelPath),
                    IsDir = false,
                    Size = tfe.Size,
                    Mtime = tfe.Mtime,
                    LockToken = tfe.LockToken,
                    LockOwner = tfe.LockOwner
                };
            }

            if (norm == "/")
            {
                DirSnapshot rSnap = GetDirSnapshot("/", false);
                if (rSnap != null && rSnap.Self != null) return rSnap.Self;
                return new DirItem { RelPath = "/", Name = "ServLynx Drive", IsDir = true, Mtime = DateTimeOffsetToUnix(DateTimeOffset.UtcNow) };
            }

            string parent = GetParentPath(norm);
            string target = GetBaseName(norm);
            DirSnapshot pSnap = GetDirSnapshot(parent, false);
            if (pSnap != null)
            {
                DirItem item;
                if (pSnap.Children.TryGetValue(target, out item))
                {
                    canonicalPath = item.RelPath;
                    return item;
                }
                return null;
            }

            // Segment walk fallback if parent casing differed
            string[] segs = norm.TrimStart('/').Split('/');
            string cur = "/";
            DirItem last = null;
            for (int i = 0; i < segs.Length; i++)
            {
                DirSnapshot cs = GetDirSnapshot(cur, false);
                if (cs == null) return null;
                DirItem found;
                if (!cs.Children.TryGetValue(segs[i], out found)) return null;
                if (i < segs.Length - 1 && !found.IsDir) return null;
                cur = found.RelPath;
                last = found;
            }
            if (last != null) canonicalPath = last.RelPath;
            return last;
        }

        private static void HandlePropfind(NetworkStream ns, string relPath, Dictionary<string, string> headers, bool keepAlive)
        {
            string depth = headers.ContainsKey("Depth") ? headers["Depth"] : "1";
            string canon;
            bool isTrans;
            DirItem entry = ResolveEntry(relPath, out canon, out isTrans);
            if (entry == null)
            {
                SendSimpleResponse(ns, 404, "Not Found", "text/plain", Encoding.UTF8.GetBytes("Not found"), keepAlive);
                return;
            }

            StringBuilder xml = new StringBuilder();
            xml.Append("<?xml version=\"1.0\" encoding=\"utf-8\"?>\n");
            xml.Append("<D:multistatus xmlns:D=\"DAV:\">\n");

            DirSnapshot dirSnap = null;
            if (entry.IsDir)
            {
                dirSnap = GetDirSnapshot(canon, false);
                if (dirSnap != null && dirSnap.Self != null) entry = dirSnap.Self;
            }

            AppendPropfindEntry(xml, entry, dirSnap != null && dirSnap.HasQuota ? dirSnap : null);

            if (entry.IsDir && !depth.Equals("0", StringComparison.Ordinal))
            {
                if (dirSnap == null)
                {
                    SendSimpleResponse(ns, 503, "Service Unavailable", "text/plain", Encoding.UTF8.GetBytes("Directory unavailable"), keepAlive);
                    return;
                }
                HashSet<string> emitted = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
                foreach (KeyValuePair<string, DirItem> kv in dirSnap.Children)
                {
                    DirItem ch = kv.Value;
                    TempFileEntry tOverride;
                    if (IsTransientTemp(ch.RelPath) && TempFiles.TryGetValue(ch.RelPath, out tOverride))
                    {
                        ch = new DirItem {
                            RelPath = ch.RelPath,
                            Name = ch.Name,
                            IsDir = false,
                            Size = tOverride.Size,
                            Mtime = tOverride.Mtime,
                            LockToken = tOverride.LockToken,
                            LockOwner = tOverride.LockOwner
                        };
                    }
                    AppendPropfindEntry(xml, ch, null);
                    emitted.Add(ch.Name);
                }

                string dirPrefix = canon == "/" ? "/" : (canon + "/");
                foreach (KeyValuePair<string, TempFileEntry> tkv in TempFiles)
                {
                    if (!tkv.Value.RelPath.StartsWith(dirPrefix, StringComparison.OrdinalIgnoreCase)) continue;
                    string rem = tkv.Value.RelPath.Substring(dirPrefix.Length);
                    if (rem.IndexOf('/') >= 0 || emitted.Contains(rem)) continue;
                    AppendPropfindEntry(xml, new DirItem {
                        RelPath = tkv.Value.RelPath,
                        Name = rem,
                        IsDir = false,
                        Size = tkv.Value.Size,
                        Mtime = tkv.Value.Mtime,
                        LockToken = tkv.Value.LockToken,
                        LockOwner = tkv.Value.LockOwner
                    }, null);
                }
            }

            xml.Append("</D:multistatus>\n");
            byte[] outBytes = Encoding.UTF8.GetBytes(xml.ToString());
            Dictionary<string, string> extra = new Dictionary<string, string> { { "DAV", "1, 2" } };
            SendSimpleResponse(ns, 207, "Multi-Status", "application/xml; charset=utf-8", outBytes, keepAlive, extra);
        }

        private static void AppendPropfindEntry(StringBuilder xml, DirItem item, DirSnapshot quotaSnap)
        {
            string href = SecurityElement.Escape(LocalHrefFor(item.RelPath, item.IsDir));
            long ts = item.Mtime > 0 ? item.Mtime : DateTimeOffsetToUnix(DateTimeOffset.UtcNow);
            DateTime dt = UnixToUtc(ts);
            string httpDate = dt.ToString("ddd, dd MMM yyyy HH:mm:ss", CultureInfo.InvariantCulture) + " GMT";
            string isoDate = dt.ToString("yyyy-MM-ddTHH:mm:ssZ", CultureInfo.InvariantCulture);
            string etag = "\"" + Md5Hex(item.RelPath + ":" + ts + ":" + item.Size) + "\"";
            string display = SecurityElement.Escape(string.IsNullOrEmpty(item.Name) ? "ServLynx Drive" : item.Name);

            xml.Append("  <D:response>\n");
            xml.Append("    <D:href>").Append(href).Append("</D:href>\n");
            xml.Append("    <D:propstat>\n      <D:prop>\n");
            xml.Append("        <D:displayname>").Append(display).Append("</D:displayname>\n");
            if (item.IsDir)
            {
                xml.Append("        <D:resourcetype><D:collection/></D:resourcetype>\n");
                xml.Append("        <D:getcontentlength>0</D:getcontentlength>\n");
                xml.Append("        <D:getcontenttype>httpd/unix-directory</D:getcontenttype>\n");
                if (quotaSnap != null && quotaSnap.HasQuota)
                {
                    xml.Append("        <D:quota-available-bytes>").Append(quotaSnap.QuotaAvail).Append("</D:quota-available-bytes>\n");
                    xml.Append("        <D:quota-used-bytes>").Append(quotaSnap.QuotaUsed).Append("</D:quota-used-bytes>\n");
                }
            }
            else
            {
                xml.Append("        <D:resourcetype/>\n");
                xml.Append("        <D:getcontentlength>").Append(item.Size).Append("</D:getcontentlength>\n");
                xml.Append("        <D:getcontenttype>").Append(SecurityElement.Escape(DetectMime(item.Name))).Append("</D:getcontenttype>\n");
            }
            xml.Append("        <D:getlastmodified>").Append(httpDate).Append("</D:getlastmodified>\n");
            xml.Append("        <D:creationdate>").Append(isoDate).Append("</D:creationdate>\n");
            xml.Append("        <D:getetag>").Append(etag).Append("</D:getetag>\n");
            xml.Append("        <D:supportedlock>\n");
            xml.Append("          <D:lockentry><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockentry>\n");
            xml.Append("          <D:lockentry><D:lockscope><D:shared/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockentry>\n");
            xml.Append("        </D:supportedlock>\n");
            if (!item.IsDir && !string.IsNullOrEmpty(item.LockToken))
            {
                xml.Append("        <D:lockdiscovery><D:activelock>\n");
                xml.Append("          <D:locktype><D:write/></D:locktype>\n");
                xml.Append("          <D:lockscope><D:exclusive/></D:lockscope>\n");
                xml.Append("          <D:depth>0</D:depth>\n");
                xml.Append("          <D:owner>").Append(SecurityElement.Escape(string.IsNullOrEmpty(item.LockOwner) ? "ServLynx" : item.LockOwner)).Append("</D:owner>\n");
                xml.Append("          <D:timeout>Second-3600</D:timeout>\n");
                xml.Append("          <D:locktoken><D:href>").Append(SecurityElement.Escape(item.LockToken)).Append("</D:href></D:locktoken>\n");
                xml.Append("        </D:activelock></D:lockdiscovery>\n");
            }
            xml.Append("      </D:prop>\n      <D:status>HTTP/1.1 200 OK</D:status>\n    </D:propstat>\n  </D:response>\n");
        }

        private static string BlobBinPath(string relPath)
        {
            return Path.Combine(BlobDir, Md5Hex(relPath.ToLowerInvariant()) + ".bin");
        }

        private static string BlobMetaPath(string relPath)
        {
            return Path.Combine(BlobDir, Md5Hex(relPath.ToLowerInvariant()) + ".json");
        }

        private static bool IsBlobFresh(string relPath, long expectedSize, long expectedMtime)
        {
            string bin = BlobBinPath(relPath);
            string meta = BlobMetaPath(relPath);
            if (!File.Exists(bin) || !File.Exists(meta)) return false;
            try
            {
                FileInfo fi = new FileInfo(bin);
                if (fi.Length != expectedSize) return false;
                string raw = File.ReadAllText(meta, Encoding.UTF8);
                JavaScriptSerializer ser = new JavaScriptSerializer();
                Dictionary<string, object> d = ser.Deserialize<Dictionary<string, object>>(raw);
                long mSize = d.ContainsKey("size") ? Convert.ToInt64(d["size"]) : -1;
                long mMtime = d.ContainsKey("mtime") ? Convert.ToInt64(d["mtime"]) : -1;
                if (mSize != expectedSize) return false;
                if (expectedMtime > 0 && mMtime > 0 && Math.Abs(mMtime - expectedMtime) > 2) return false;
                return true;
            }
            catch
            {
                return false;
            }
        }

        private static void WriteBlobMeta(string relPath, long size, long mtime)
        {
            Dictionary<string, object> meta = new Dictionary<string, object> {
                { "path", relPath },
                { "size", size },
                { "mtime", mtime },
                { "cached_at", DateTimeOffsetToUnix(DateTimeOffset.UtcNow) }
            };
            JavaScriptSerializer ser = new JavaScriptSerializer();
            string mp = BlobMetaPath(relPath);
            string tmp = mp + ".tmp";
            File.WriteAllText(tmp, ser.Serialize(meta), Encoding.UTF8);
            if (File.Exists(mp)) File.Delete(mp);
            File.Move(tmp, mp);
        }

        private static void EnsureCadFolderHydrated(string parentDir, string priorityName = "")
        {
            DateTime lastHydrated;
            if (HydratedDirs.TryGetValue(parentDir, out lastHydrated) && DateTime.UtcNow < lastHydrated)
            {
                return;
            }
            DirSnapshot snap = GetDirSnapshot(parentDir, false);
            if (snap == null) return;

            List<DirItem> missingCadItems = new List<DirItem>();
            int totalCad = 0;
            foreach (KeyValuePair<string, DirItem> kv in snap.Children)
            {
                DirItem it = kv.Value;
                if (it.IsDir || IsTransientTemp(it.RelPath) || !IsCadFileName(it.Name)) continue;
                if (it.Size <= 0 || it.Size > 16L * 1024L * 1024L) continue;
                totalCad++;
                if (!IsBlobFresh(it.RelPath, it.Size, it.Mtime))
                {
                    missingCadItems.Add(it);
                }
            }
            if (totalCad < 2 || missingCadItems.Count < 2)
            {
                HydratedDirs[parentDir] = DateTime.UtcNow.AddSeconds(30);
                return;
            }

            missingCadItems.Sort(delegate(DirItem a, DirItem b) {
                bool ap = !string.IsNullOrEmpty(priorityName) && a.Name.Equals(priorityName, StringComparison.OrdinalIgnoreCase);
                bool bp = !string.IsNullOrEmpty(priorityName) && b.Name.Equals(priorityName, StringComparison.OrdinalIgnoreCase);
                if (ap != bp) return ap ? -1 : 1;
                string ea = Path.GetExtension(a.Name ?? "").ToLowerInvariant();
                string eb = Path.GetExtension(b.Name ?? "").ToLowerInvariant();
                int pa = (ea == ".sldasm" || ea == ".slddrw") ? 0 : (ea == ".sldprt" ? 1 : 2);
                int pb = (eb == ".sldasm" || eb == ".slddrw") ? 0 : (eb == ".sldprt" ? 1 : 2);
                if (pa != pb) return pa.CompareTo(pb);
                return a.Size.CompareTo(b.Size);
            });

            object hLock = HydrateLocks.GetOrAdd(parentDir, delegate { return new object(); });
            lock (hLock)
            {
                if (HydratedDirs.TryGetValue(parentDir, out lastHydrated) && DateTime.UtcNow < lastHydrated)
                {
                    return;
                }
                JavaScriptSerializer ser = new JavaScriptSerializer();
                List<string> remaining = new List<string>();
                foreach (DirItem mi in missingCadItems) remaining.Add(mi.Name);

                bool hadFailure = false;
                for (int round = 0; round < 35 && remaining.Count > 0; round++)
                {
                    int batchLimit = 20;
                    RemoteResponse rr = null;
                    for (int attempt = 0; attempt < 2; attempt++)
                    {
                        List<string> batchNames = new List<string>();
                        for (int bi = 0; bi < remaining.Count && bi < batchLimit; bi++)
                        {
                            batchNames.Add(remaining[bi]);
                        }
                        string reqBody = ser.Serialize(new Dictionary<string, object> { { "names", batchNames } });
                        rr = CallRemote(
                            "POST",
                            RemoteUrlFor(parentDir, "?slx_bundle=1&max_bytes=12582912&max_files=" + batchLimit),
                            new Dictionary<string, string> { { "Content-Type", "application/json" } },
                            Encoding.UTF8.GetBytes(reqBody),
                            null,
                            55000
                        );
                        if (rr.StatusCode == 200 && rr.Body.Length > 0) break;
                        batchLimit = 8;
                        Thread.Sleep(500);
                    }
                    if (rr == null || rr.StatusCode != 200 || rr.Body.Length == 0)
                    {
                        hadFailure = true;
                        Log("Bundle hydration stopped on HTTP " + (rr != null ? rr.StatusCode : 0) + " for " + parentDir);
                        break;
                    }
                    int extracted = 0;
                    string tmpZip = Path.Combine(TempDir, "bnd_" + Guid.NewGuid().ToString("N") + ".zip");
                    try
                    {
                        File.WriteAllBytes(tmpZip, rr.Body);
                        using (ZipArchive za = ZipFile.OpenRead(tmpZip))
                        {
                            Dictionary<string, long> mtimeMap = new Dictionary<string, long>(StringComparer.OrdinalIgnoreCase);
                            ZipArchiveEntry mfEntry = za.GetEntry("_slx_manifest.json");
                            if (mfEntry != null)
                            {
                                using (Stream ms = mfEntry.Open())
                                using (StreamReader sr = new StreamReader(ms, Encoding.UTF8))
                                {
                                    Dictionary<string, object> mf = ser.Deserialize<Dictionary<string, object>>(sr.ReadToEnd());
                                    if (mf.ContainsKey("files") && mf["files"] is System.Collections.ArrayList)
                                    {
                                        foreach (object fo in (System.Collections.ArrayList)mf["files"])
                                        {
                                            Dictionary<string, object> fd = fo as Dictionary<string, object>;
                                            if (fd != null && fd.ContainsKey("name"))
                                            {
                                                string fn = Convert.ToString(fd["name"]);
                                                long fm = fd.ContainsKey("mtime") ? Convert.ToInt64(fd["mtime"]) : 0;
                                                mtimeMap[fn] = fm;
                                            }
                                        }
                                    }
                                }
                            }
                            foreach (ZipArchiveEntry ze in za.Entries)
                            {
                                if (ze.FullName == "_slx_manifest.json" || string.IsNullOrEmpty(ze.Name)) continue;
                                string childRel = NormalizeRelPath((parentDir == "/" ? "" : parentDir) + "/" + ze.Name);
                                string targetBin = BlobBinPath(childRel);
                                string stageBin = targetBin + ".part";
                                ze.ExtractToFile(stageBin, true);
                                long extractedLen = new FileInfo(stageBin).Length;
                                if (File.Exists(targetBin)) File.Delete(targetBin);
                                File.Move(stageBin, targetBin);
                                long mt = mtimeMap.ContainsKey(ze.Name) && mtimeMap[ze.Name] > 0
                                    ? mtimeMap[ze.Name]
                                    : (snap.Children.ContainsKey(ze.Name) ? snap.Children[ze.Name].Mtime : DateTimeOffsetToUnix(DateTimeOffset.UtcNow));
                                WriteBlobMeta(childRel, extractedLen, mt);
                                remaining.RemoveAll(delegate(string x) { return x.Equals(ze.Name, StringComparison.OrdinalIgnoreCase); });
                                extracted++;
                            }
                        }
                    }
                    finally
                    {
                        if (File.Exists(tmpZip)) { try { File.Delete(tmpZip); } catch { } }
                    }
                    if (extracted == 0) break;
                }
                HydratedDirs[parentDir] = DateTime.UtcNow.AddSeconds(hadFailure ? 120 : 30);
            }
        }

        private static void HandleGetOrHead(NetworkStream ns, bool isHead, string relPath, Dictionary<string, string> headers, bool keepAlive)
        {
            string canon;
            bool isTrans;
            DirItem entry = ResolveEntry(relPath, out canon, out isTrans);
            if (entry == null)
            {
                SendSimpleResponse(ns, 404, "Not Found", "text/plain", Encoding.UTF8.GetBytes("Not found"), keepAlive);
                return;
            }
            if (entry.IsDir)
            {
                byte[] html = Encoding.UTF8.GetBytes("<h3>Pasta: " + SecurityElement.Escape(canon) + "</h3>");
                SendSimpleResponse(ns, 200, "OK", "text/html; charset=utf-8", html, keepAlive);
                return;
            }

            if (isTrans)
            {
                TempFileEntry tfe;
                if (TempFiles.TryGetValue(canon, out tfe) && File.Exists(tfe.LocalFile))
                {
                    ServeFileWithRange(ns, isHead, tfe.LocalFile, DetectMime(entry.Name), entry.Name, canon, tfe.Size, tfe.Mtime, headers, keepAlive);
                    return;
                }
            }

            string parentDir = GetParentPath(canon);
            if (IsCadFileName(entry.Name) && !IsBlobFresh(canon, entry.Size, entry.Mtime))
            {
                EnsureCadFolderHydrated(parentDir, entry.Name);
            }

            string binPath = BlobBinPath(canon);
            if (!IsBlobFresh(canon, entry.Size, entry.Mtime))
            {
                object fLock = FileLocks.GetOrAdd(canon, delegate { return new object(); });
                lock (fLock)
                {
                    if (!IsBlobFresh(canon, entry.Size, entry.Mtime))
                    {
                        string tmpDl = binPath + ".dl";
                        int status = DownloadRemoteToFile(RemoteUrlFor(canon, null), tmpDl);
                        if (status != 200 || !File.Exists(tmpDl))
                        {
                            if (File.Exists(tmpDl)) { try { File.Delete(tmpDl); } catch { } }
                            int code = (status == 403 || status == 423 || status == 503) ? status : 404;
                            SendSimpleResponse(ns, code, "Error", "text/plain", Encoding.UTF8.GetBytes("Remote error"), keepAlive);
                            return;
                        }
                        long dlLen = new FileInfo(tmpDl).Length;
                        if (File.Exists(binPath)) File.Delete(binPath);
                        File.Move(tmpDl, binPath);
                        long mt = entry.Mtime > 0 ? entry.Mtime : DateTimeOffsetToUnix(DateTimeOffset.UtcNow);
                        WriteBlobMeta(canon, dlLen, mt);
                        entry.Size = dlLen;
                    }
                }
            }

            ServeFileWithRange(ns, isHead, binPath, DetectMime(entry.Name), entry.Name, canon, entry.Size, entry.Mtime, headers, keepAlive);
        }

        private static string ResolveTargetPath(string relPath)
        {
            string norm = NormalizeRelPath(relPath);
            if (norm == "/") return "/";
            string canon;
            bool isTrans;
            DirItem existing = ResolveEntry(norm, out canon, out isTrans);
            if (existing != null) return canon;
            string pCanon;
            bool pTrans;
            DirItem parentEntry = ResolveEntry(GetParentPath(norm), out pCanon, out pTrans);
            if (parentEntry != null && parentEntry.IsDir)
            {
                return (pCanon == "/" ? "" : pCanon) + "/" + GetBaseName(norm);
            }
            return norm;
        }

        private static void HandlePut(NetworkStream ns, string relPath, Dictionary<string, string> headers, byte[] bodyMem, string bodyTempFile, bool keepAlive)
        {
            string norm = NormalizeRelPath(relPath);
            string canon;
            bool isTransExisting;
            DirItem existing = ResolveEntry(norm, out canon, out isTransExisting);
            bool existed = (existing != null);
            if (!existed) canon = ResolveTargetPath(norm);

            if (IsTransientTemp(canon))
            {
                string tFile = Path.Combine(TempDir, "tr_" + Md5Hex(canon.ToLowerInvariant()) + ".bin");
                if (bodyTempFile != null && File.Exists(bodyTempFile))
                {
                    if (File.Exists(tFile)) File.Delete(tFile);
                    File.Copy(bodyTempFile, tFile, true);
                }
                else
                {
                    File.WriteAllBytes(tFile, bodyMem ?? new byte[0]);
                }
                long sz = new FileInfo(tFile).Length;
                long mt = DateTimeOffsetToUnix(DateTimeOffset.UtcNow);
                TempFiles[canon] = new TempFileEntry {
                    RelPath = canon,
                    LocalFile = tFile,
                    Size = sz,
                    Mtime = mt,
                    LockToken = existed && existing != null ? existing.LockToken : "",
                    LockOwner = existed && existing != null ? existing.LockOwner : ""
                };
                SendSimpleResponse(ns, existed ? 204 : 201, existed ? "No Content" : "Created", "text/plain", new byte[0], keepAlive);
                return;
            }

            Dictionary<string, string> fwdHdrs = new Dictionary<string, string>();
            string ifHdr;
            if (headers.TryGetValue("If", out ifHdr)) fwdHdrs["If"] = ifHdr;
            string ctHdr;
            if (headers.TryGetValue("Content-Type", out ctHdr)) fwdHdrs["Content-Type"] = ctHdr;

            RemoteResponse rr = CallRemote("PUT", RemoteUrlFor(canon, null), fwdHdrs, bodyMem, bodyTempFile, 120000);
            if (rr.StatusCode >= 200 && rr.StatusCode < 300)
            {
                string binPath = BlobBinPath(canon);
                long finalSize = 0;
                if (bodyTempFile != null && File.Exists(bodyTempFile))
                {
                    if (File.Exists(binPath)) File.Delete(binPath);
                    File.Copy(bodyTempFile, binPath, true);
                    finalSize = new FileInfo(binPath).Length;
                }
                else
                {
                    byte[] data = bodyMem ?? new byte[0];
                    File.WriteAllBytes(binPath, data);
                    finalSize = data.Length;
                }
                long nowTs = DateTimeOffsetToUnix(DateTimeOffset.UtcNow);
                WriteBlobMeta(canon, finalSize, nowTs);
                UpsertDirSnapshotItem(GetParentPath(canon), GetBaseName(canon), false, finalSize, nowTs);
            }
            SendSimpleResponse(ns, rr.StatusCode > 0 ? rr.StatusCode : 502, "Status", "text/plain; charset=utf-8", rr.Body, keepAlive);
        }

        private static void HandleMkcol(NetworkStream ns, string relPath, bool keepAlive)
        {
            string norm = NormalizeRelPath(relPath);
            RemoteResponse rr = CallRemote("MKCOL", RemoteUrlFor(norm, null), null, null, null, 30000);
            if (rr.StatusCode == 201)
            {
                UpsertDirSnapshotItem(GetParentPath(norm), GetBaseName(norm), true, 0, DateTimeOffsetToUnix(DateTimeOffset.UtcNow));
            }
            SendSimpleResponse(ns, rr.StatusCode > 0 ? rr.StatusCode : 502, "Status", "text/plain", rr.Body, keepAlive);
        }

        private static void HandleDelete(NetworkStream ns, string relPath, Dictionary<string, string> headers, bool keepAlive)
        {
            string canon;
            bool isTrans;
            DirItem entry = ResolveEntry(relPath, out canon, out isTrans);
            if (IsTransientTemp(canon))
            {
                TempFileEntry removed;
                if (TempFiles.TryRemove(canon, out removed))
                {
                    if (File.Exists(removed.LocalFile)) { try { File.Delete(removed.LocalFile); } catch { } }
                }
                // Check if remote also had an old copy
                DirSnapshot pSnap = GetDirSnapshot(GetParentPath(canon), false);
                bool onRemote = pSnap != null && pSnap.Children.ContainsKey(GetBaseName(canon));
                if (!onRemote)
                {
                    SendSimpleResponse(ns, 204, "No Content", "text/plain", new byte[0], keepAlive);
                    return;
                }
            }

            Dictionary<string, string> fwdHdrs = new Dictionary<string, string>();
            string ifHdr;
            if (headers.TryGetValue("If", out ifHdr)) fwdHdrs["If"] = ifHdr;
            RemoteResponse rr = CallRemote("DELETE", RemoteUrlFor(canon, null), fwdHdrs, null, null, 35000);
            if (rr.StatusCode == 204 || rr.StatusCode == 200)
            {
                InvalidateLocalFile(canon);
                RemoveDirSnapshotItem(GetParentPath(canon), GetBaseName(canon));
            }
            SendSimpleResponse(ns, rr.StatusCode > 0 ? rr.StatusCode : 502, "Status", "text/plain", rr.Body, keepAlive);
        }

        private static void HandleMoveOrCopy(NetworkStream ns, string method, string relPath, Dictionary<string, string> headers, bool keepAlive)
        {
            string destRaw = headers.ContainsKey("Destination") ? headers["Destination"] : "";
            string destRel = ExtractRelPathFromDestination(destRaw);
            if (string.IsNullOrEmpty(destRel))
            {
                SendSimpleResponse(ns, 403, "Forbidden", "text/plain", Encoding.UTF8.GetBytes("Invalid destination"), keepAlive);
                return;
            }

            string srcCanon;
            bool srcIsTrans;
            DirItem srcEntry = ResolveEntry(relPath, out srcCanon, out srcIsTrans);
            string dstCanon;
            bool dstIsTrans;
            DirItem dstEntry = ResolveEntry(destRel, out dstCanon, out dstIsTrans);

            string ov = headers.ContainsKey("Overwrite") ? headers["Overwrite"].ToUpperInvariant() : "T";
            if (ov == "F" && dstEntry != null)
            {
                SendSimpleResponse(ns, 412, "Precondition Failed", "text/plain", Encoding.UTF8.GetBytes("Precondition Failed"), keepAlive);
                return;
            }

            // SolidWorks/Word atomic save: MOVE local transient file -> real destination file via atomic remote PUT
            TempFileEntry tfe;
            if (method == "MOVE" && IsTransientTemp(srcCanon) && TempFiles.TryGetValue(srcCanon, out tfe) && File.Exists(tfe.LocalFile) && !IsTransientTemp(dstCanon))
            {
                Dictionary<string, string> fwdHdrs = new Dictionary<string, string>();
                string ifHdr;
                if (headers.TryGetValue("If", out ifHdr)) fwdHdrs["If"] = ifHdr;
                RemoteResponse putRr = CallRemote("PUT", RemoteUrlFor(dstCanon, null), fwdHdrs, null, tfe.LocalFile, 120000);
                if (putRr.StatusCode >= 200 && putRr.StatusCode < 300)
                {
                    string dstBin = BlobBinPath(dstCanon);
                    long sz = new FileInfo(tfe.LocalFile).Length;
                    if (File.Exists(dstBin)) File.Delete(dstBin);
                    File.Copy(tfe.LocalFile, dstBin, true);
                    long nowTs = DateTimeOffsetToUnix(DateTimeOffset.UtcNow);
                    WriteBlobMeta(dstCanon, sz, nowTs);
                    UpsertDirSnapshotItem(GetParentPath(dstCanon), GetBaseName(dstCanon), false, sz, nowTs);

                    TempFileEntry rem;
                    if (TempFiles.TryRemove(srcCanon, out rem))
                    {
                        try { File.Delete(rem.LocalFile); } catch { }
                    }
                    int retCode = dstEntry != null ? 204 : 201;
                    SendSimpleResponse(ns, retCode, retCode == 204 ? "No Content" : "Created", "text/plain", new byte[0], keepAlive);
                    return;
                }
                SendSimpleResponse(ns, putRr.StatusCode > 0 ? putRr.StatusCode : 502, "Status", "text/plain", putRr.Body, keepAlive);
                return;
            }

            // Real -> real MOVE or COPY on server
            Dictionary<string, string> remoteHdrs = new Dictionary<string, string>();
            remoteHdrs["Destination"] = RemoteUrlFor(dstCanon, null);
            remoteHdrs["Overwrite"] = ov;
            string ifMoveHdr;
            if (headers.TryGetValue("If", out ifMoveHdr)) remoteHdrs["If"] = ifMoveHdr;

            RemoteResponse rr = CallRemote(method, RemoteUrlFor(srcCanon, null), remoteHdrs, null, null, 45000);
            if (rr.StatusCode >= 200 && rr.StatusCode < 300)
            {
                if (method == "MOVE")
                {
                    InvalidateLocalFile(srcCanon);
                    RemoveDirSnapshotItem(GetParentPath(srcCanon), GetBaseName(srcCanon));
                    DirSnapshot dummySrc;
                    DirCache.TryRemove(srcCanon, out dummySrc);
                }
                InvalidateLocalFile(dstCanon);
                DirSnapshot dummy;
                DirCache.TryRemove(GetParentPath(dstCanon), out dummy);
                DirCache.TryRemove(dstCanon, out dummy);
            }
            SendSimpleResponse(ns, rr.StatusCode > 0 ? rr.StatusCode : 502, "Status", "text/plain", rr.Body, keepAlive);
        }

        private static string ExtractRelPathFromDestination(string destHdr)
        {
            if (string.IsNullOrEmpty(destHdr)) return null;
            try
            {
                string path = destHdr;
                if (destHdr.StartsWith("http://", StringComparison.OrdinalIgnoreCase) || destHdr.StartsWith("https://", StringComparison.OrdinalIgnoreCase))
                {
                    path = new Uri(destHdr).AbsolutePath;
                }
                string rel;
                return TryExtractRelPath(path, out rel) ? rel : null;
            }
            catch
            {
                return null;
            }
        }

        private static void HandleLock(NetworkStream ns, string relPath, Dictionary<string, string> headers, bool keepAlive)
        {
            string canon = ResolveTargetPath(relPath);

            if (IsTransientTemp(canon))
            {
                string tok = "opaquelocktoken:" + Guid.NewGuid().ToString("N");
                TempFileEntry tfe;
                if (TempFiles.TryGetValue(canon, out tfe))
                {
                    if (!string.IsNullOrEmpty(tfe.LockToken)) tok = tfe.LockToken;
                    else tfe.LockToken = tok;
                    tfe.LockOwner = _config.login;
                }
                string lxml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n" +
                              "<D:prop xmlns:D=\"DAV:\"><D:lockdiscovery><D:activelock>\n" +
                              "  <D:locktype><D:write/></D:locktype>\n" +
                              "  <D:lockscope><D:exclusive/></D:lockscope>\n" +
                              "  <D:depth>0</D:depth>\n" +
                              "  <D:owner>" + SecurityElement.Escape(_config.login) + "</D:owner>\n" +
                              "  <D:timeout>Second-3600</D:timeout>\n" +
                              "  <D:locktoken><D:href>" + tok + "</D:href></D:locktoken>\n" +
                              "</D:activelock></D:lockdiscovery></D:prop>\n";
                SendSimpleResponse(ns, 200, "OK", "application/xml; charset=utf-8", Encoding.UTF8.GetBytes(lxml), keepAlive,
                    new Dictionary<string, string> { { "Lock-Token", "<" + tok + ">" } });
                return;
            }

            Dictionary<string, string> fwdHdrs = new Dictionary<string, string>();
            string ifHdr;
            if (headers.TryGetValue("If", out ifHdr)) fwdHdrs["If"] = ifHdr;
            RemoteResponse rr = CallRemote("LOCK", RemoteUrlFor(canon, null), fwdHdrs, null, null, 25000);
            Dictionary<string, string> extra = new Dictionary<string, string>();
            if (rr.Headers != null && !string.IsNullOrEmpty(rr.Headers["Lock-Token"]))
            {
                extra["Lock-Token"] = rr.Headers["Lock-Token"];
            }
            DirSnapshot dummy;
            DirCache.TryRemove(GetParentPath(canon), out dummy);
            string ct = rr.StatusCode == 200 ? "application/xml; charset=utf-8" : "text/plain; charset=utf-8";
            SendSimpleResponse(ns, rr.StatusCode > 0 ? rr.StatusCode : 502, "Status", ct, rr.Body, keepAlive, extra);
        }

        private static void HandleUnlock(NetworkStream ns, string relPath, Dictionary<string, string> headers, bool keepAlive)
        {
            string canon;
            bool isTrans;
            ResolveEntry(relPath, out canon, out isTrans);
            if (IsTransientTemp(canon))
            {
                TempFileEntry tfe;
                if (TempFiles.TryGetValue(canon, out tfe))
                {
                    tfe.LockToken = "";
                }
                SendSimpleResponse(ns, 204, "No Content", "text/plain", new byte[0], keepAlive);
                return;
            }
            Dictionary<string, string> fwdHdrs = new Dictionary<string, string>();
            string lt;
            if (headers.TryGetValue("Lock-Token", out lt)) fwdHdrs["Lock-Token"] = lt;
            RemoteResponse rr = CallRemote("UNLOCK", RemoteUrlFor(canon, null), fwdHdrs, null, null, 25000);
            DirSnapshot dummy;
            DirCache.TryRemove(GetParentPath(canon), out dummy);
            SendSimpleResponse(ns, rr.StatusCode > 0 ? rr.StatusCode : 502, "Status", "text/plain", rr.Body, keepAlive);
        }

        private static void InvalidateLocalFile(string relPath)
        {
            string b = BlobBinPath(relPath);
            string m = BlobMetaPath(relPath);
            if (File.Exists(b)) { try { File.Delete(b); } catch { } }
            if (File.Exists(m)) { try { File.Delete(m); } catch { } }
        }

        private static void UpsertDirSnapshotItem(string dirPath, string name, bool isDir, long size, long mtime)
        {
            DirSnapshot snap;
            if (!DirCache.TryGetValue(dirPath, out snap)) return;
            lock (snap)
            {
                string childRel = (dirPath == "/" ? "" : dirPath) + "/" + name;
                snap.Children[name] = new DirItem {
                    RelPath = childRel,
                    Name = name,
                    IsDir = isDir,
                    Size = isDir ? 0 : size,
                    Mtime = mtime
                };
            }
        }

        private static void RemoveDirSnapshotItem(string dirPath, string name)
        {
            DirSnapshot snap;
            if (!DirCache.TryGetValue(dirPath, out snap)) return;
            lock (snap)
            {
                snap.Children.Remove(name);
            }
        }

        private static RemoteResponse CallRemote(string method, string url, Dictionary<string, string> extraHdrs, byte[] bodyMem, string bodyFile, int timeoutMs)
        {
            RemoteResponse res = new RemoteResponse();
            try
            {
                HttpWebRequest req = (HttpWebRequest)WebRequest.Create(url);
                req.Method = method;
                req.Timeout = timeoutMs;
                req.ReadWriteTimeout = timeoutMs;
                req.UserAgent = "ServLynxLocalAgent/1.0";
                req.Headers["Authorization"] = _authHeaderValue;
                req.KeepAlive = true;
                req.AllowAutoRedirect = false;

                if (extraHdrs != null)
                {
                    foreach (KeyValuePair<string, string> kv in extraHdrs)
                    {
                        if (kv.Key.Equals("Content-Type", StringComparison.OrdinalIgnoreCase))
                        {
                            req.ContentType = kv.Value;
                        }
                        else
                        {
                            req.Headers[kv.Key] = kv.Value;
                        }
                    }
                }

                if (bodyFile != null && File.Exists(bodyFile))
                {
                    long len = new FileInfo(bodyFile).Length;
                    req.ContentLength = len;
                    using (Stream rs = req.GetRequestStream())
                    using (FileStream fs = File.OpenRead(bodyFile))
                    {
                        fs.CopyTo(rs, 65536);
                    }
                }
                else if (bodyMem != null)
                {
                    req.ContentLength = bodyMem.Length;
                    using (Stream rs = req.GetRequestStream())
                    {
                        if (bodyMem.Length > 0) rs.Write(bodyMem, 0, bodyMem.Length);
                    }
                }
                else if (method == "PUT" || method == "POST")
                {
                    req.ContentLength = 0;
                }

                using (HttpWebResponse resp = (HttpWebResponse)req.GetResponse())
                {
                    res.StatusCode = (int)resp.StatusCode;
                    res.Headers = resp.Headers;
                    using (Stream s = resp.GetResponseStream())
                    {
                        res.Body = ReadAllBytes(s);
                    }
                }
            }
            catch (WebException wex)
            {
                HttpWebResponse er = wex.Response as HttpWebResponse;
                if (er != null)
                {
                    res.StatusCode = (int)er.StatusCode;
                    res.Headers = er.Headers;
                    try
                    {
                        using (Stream s = er.GetResponseStream())
                        {
                            res.Body = ReadAllBytes(s);
                        }
                    }
                    catch { }
                    er.Close();
                }
                else
                {
                    res.StatusCode = 503;
                    res.ErrorText = wex.Message;
                }
            }
            catch (Exception ex)
            {
                res.StatusCode = 502;
                res.ErrorText = ex.Message;
            }
            return res;
        }

        private static int DownloadRemoteToFile(string url, string destPath)
        {
            try
            {
                HttpWebRequest req = (HttpWebRequest)WebRequest.Create(url);
                req.Method = "GET";
                req.Timeout = 90000;
                req.ReadWriteTimeout = 90000;
                req.UserAgent = "ServLynxLocalAgent/1.0";
                req.Headers["Authorization"] = _authHeaderValue;
                req.KeepAlive = true;

                using (HttpWebResponse resp = (HttpWebResponse)req.GetResponse())
                {
                    int code = (int)resp.StatusCode;
                    using (Stream rs = resp.GetResponseStream())
                    using (FileStream fs = File.Create(destPath))
                    {
                        rs.CopyTo(fs, 65536);
                    }
                    return code;
                }
            }
            catch (WebException wex)
            {
                HttpWebResponse er = wex.Response as HttpWebResponse;
                if (er != null)
                {
                    int c = (int)er.StatusCode;
                    er.Close();
                    return c;
                }
                return 503;
            }
            catch
            {
                return 502;
            }
        }

        private static DirSnapshot ParsePropfindXml(string requestedDir, string xmlText)
        {
            try
            {
                XmlDocument doc = new XmlDocument();
                doc.XmlResolver = null;
                doc.LoadXml(xmlText);
                XmlNamespaceManager nsm = new XmlNamespaceManager(doc.NameTable);
                nsm.AddNamespace("D", "DAV:");

                XmlNodeList nodes = doc.SelectNodes("//D:response", nsm);
                if (nodes == null || nodes.Count == 0) return null;

                DirSnapshot snap = new DirSnapshot();
                snap.DirPath = requestedDir;
                snap.FetchedAtUtc = DateTime.UtcNow;

                for (int i = 0; i < nodes.Count; i++)
                {
                    XmlNode rn = nodes[i];
                    XmlNode hrefN = rn.SelectSingleNode("D:href", nsm);
                    if (hrefN == null) continue;
                    string rawHref = hrefN.InnerText.Trim();
                    string path = rawHref;
                    if (path.StartsWith("/dav.php", StringComparison.OrdinalIgnoreCase)) path = path.Substring(8);
                    else if (path.StartsWith("/dav", StringComparison.OrdinalIgnoreCase)) path = path.Substring(4);
                    string rel = NormalizeRelPath(Uri.UnescapeDataString(path));

                    DirItem item = new DirItem();
                    item.RelPath = rel;
                    XmlNode dn = rn.SelectSingleNode(".//D:displayname", nsm);
                    item.Name = dn != null && !string.IsNullOrEmpty(dn.InnerText) ? dn.InnerText : (rel == "/" ? "ServLynx Drive" : GetBaseName(rel));
                    XmlNode coll = rn.SelectSingleNode(".//D:resourcetype/D:collection", nsm);
                    item.IsDir = (coll != null);

                    XmlNode cl = rn.SelectSingleNode(".//D:getcontentlength", nsm);
                    if (cl != null) long.TryParse(cl.InnerText, out item.Size);

                    XmlNode lm = rn.SelectSingleNode(".//D:getlastmodified", nsm);
                    if (lm != null)
                    {
                        DateTimeOffset dto;
                        if (DateTimeOffset.TryParse(lm.InnerText, CultureInfo.InvariantCulture, DateTimeStyles.AssumeUniversal, out dto))
                        {
                            item.Mtime = DateTimeOffsetToUnix(dto);
                        }
                    }

                    XmlNode lt = rn.SelectSingleNode(".//D:lockdiscovery/D:activelock/D:locktoken/D:href", nsm);
                    if (lt != null) item.LockToken = lt.InnerText.Trim();
                    XmlNode lo = rn.SelectSingleNode(".//D:lockdiscovery/D:activelock/D:owner", nsm);
                    if (lo != null) item.LockOwner = lo.InnerText.Trim();

                    if (rel.Equals(requestedDir, StringComparison.OrdinalIgnoreCase))
                    {
                        snap.Self = item;
                        XmlNode qa = rn.SelectSingleNode(".//D:quota-available-bytes", nsm);
                        XmlNode qu = rn.SelectSingleNode(".//D:quota-used-bytes", nsm);
                        if (qa != null && qu != null)
                        {
                            long avail, used;
                            if (long.TryParse(qa.InnerText, out avail) && long.TryParse(qu.InnerText, out used))
                            {
                                snap.QuotaAvail = avail;
                                snap.QuotaUsed = used;
                                snap.HasQuota = true;
                            }
                        }
                    }
                    else
                    {
                        snap.Children[GetBaseName(rel)] = item;
                    }
                }
                if (snap.Self == null)
                {
                    snap.Self = new DirItem { RelPath = requestedDir, Name = requestedDir == "/" ? "ServLynx Drive" : GetBaseName(requestedDir), IsDir = true };
                }
                return snap;
            }
            catch (Exception ex)
            {
                Log("ParsePropfindXml failed: " + ex.Message);
                return null;
            }
        }

        private static void ServeFileWithRange(NetworkStream ns, bool isHead, string filePath, string mime, string filename, string canonPath, long expectedSize, long expectedMtime, Dictionary<string, string> headers, bool keepAlive)
        {
            if (!File.Exists(filePath))
            {
                SendSimpleResponse(ns, 404, "Not Found", "text/plain", Encoding.UTF8.GetBytes("Not found"), keepAlive);
                return;
            }
            long size = new FileInfo(filePath).Length;
            long start = 0;
            long end = size > 0 ? size - 1 : 0;
            bool isRange = false;

            string rangeHdr;
            if (size > 0 && headers.TryGetValue("Range", out rangeHdr))
            {
                int eq = rangeHdr.IndexOf("bytes=", StringComparison.OrdinalIgnoreCase);
                if (eq >= 0)
                {
                    string spec = rangeHdr.Substring(eq + 6).Trim();
                    int comma = spec.IndexOf(',');
                    if (comma >= 0) spec = spec.Substring(0, comma).Trim();
                    string[] parts = spec.Split('-');
                    if (parts.Length == 2)
                    {
                        if (parts[0] == "" && parts[1] != "")
                        {
                            long suffix;
                            if (long.TryParse(parts[1], out suffix))
                            {
                                start = Math.Max(0, size - suffix);
                                end = size - 1;
                                isRange = true;
                            }
                        }
                        else
                        {
                            long sVal;
                            if (long.TryParse(parts[0], out sVal))
                            {
                                start = sVal;
                                long eVal;
                                if (parts[1] != "" && long.TryParse(parts[1], out eVal)) end = Math.Min(eVal, size - 1);
                                else end = size - 1;
                                isRange = true;
                            }
                        }
                    }
                    if (isRange && (start > end || start >= size))
                    {
                        SendSimpleResponse(ns, 416, "Range Not Satisfiable", "text/plain", new byte[0], keepAlive,
                            new Dictionary<string, string> { { "Content-Range", "bytes */" + size } });
                        return;
                    }
                }
            }

            long length = size > 0 ? (end - start + 1) : 0;
            long ts = expectedMtime > 0 ? expectedMtime : DateTimeOffsetToUnix(new DateTimeOffset(File.GetLastWriteTimeUtc(filePath), TimeSpan.Zero));
            string httpDate = UnixToUtc(ts).ToString("ddd, dd MMM yyyy HH:mm:ss", CultureInfo.InvariantCulture) + " GMT";
            string etag = "\"" + Md5Hex(canonPath + ":" + ts + ":" + size) + "\"";
            string safeName = filename.Replace("\r", "").Replace("\n", "").Replace("\"", "").Replace("\\", "_");

            StringBuilder hb = new StringBuilder();
            hb.Append(isRange ? "HTTP/1.1 206 Partial Content\r\n" : "HTTP/1.1 200 OK\r\n");
            if (isRange) hb.Append("Content-Range: bytes ").Append(start).Append('-').Append(end).Append('/').Append(size).Append("\r\n");
            hb.Append("Content-Type: ").Append(mime).Append("\r\n");
            hb.Append("Accept-Ranges: bytes\r\n");
            hb.Append("Content-Disposition: inline; filename=\"").Append(safeName).Append("\"\r\n");
            hb.Append("Content-Length: ").Append(length).Append("\r\n");
            hb.Append("Last-Modified: ").Append(httpDate).Append("\r\n");
            hb.Append("ETag: ").Append(etag).Append("\r\n");
            hb.Append("Cache-Control: private, no-cache, must-revalidate\r\n");
            hb.Append("Connection: ").Append(keepAlive ? "keep-alive" : "close").Append("\r\n\r\n");

            byte[] hdrBytes = Encoding.ASCII.GetBytes(hb.ToString());
            ns.Write(hdrBytes, 0, hdrBytes.Length);

            if (!isHead && length > 0)
            {
                using (FileStream fs = new FileStream(filePath, FileMode.Open, FileAccess.Read, FileShare.ReadWrite))
                {
                    if (start > 0) fs.Seek(start, SeekOrigin.Begin);
                    byte[] buf = new byte[65536];
                    long rem = length;
                    while (rem > 0)
                    {
                        int toRead = (int)Math.Min(buf.Length, rem);
                        int got = fs.Read(buf, 0, toRead);
                        if (got <= 0) break;
                        ns.Write(buf, 0, got);
                        rem -= got;
                    }
                }
            }
            ns.Flush();
        }

        private static void SendOptions(NetworkStream ns, bool keepAlive)
        {
            Dictionary<string, string> extra = new Dictionary<string, string> {
                { "DAV", "1, 2" },
                { "MS-Author-Via", "DAV" },
                { "Allow", "OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK" },
                { "Public", "OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK" }
            };
            SendSimpleResponse(ns, 200, "OK", "text/plain", new byte[0], keepAlive, extra);
        }

        private static void SendSimpleResponse(NetworkStream ns, int code, string reason, string contentType, byte[] body, bool keepAlive, Dictionary<string, string> extraHeaders = null)
        {
            byte[] payload = body ?? new byte[0];
            StringBuilder hb = new StringBuilder();
            hb.Append("HTTP/1.1 ").Append(code).Append(' ').Append(reason).Append("\r\n");
            hb.Append("Content-Type: ").Append(contentType).Append("\r\n");
            hb.Append("Content-Length: ").Append(payload.Length).Append("\r\n");
            hb.Append("Cache-Control: no-cache, no-store\r\n");
            if (extraHeaders != null)
            {
                foreach (KeyValuePair<string, string> kv in extraHeaders)
                {
                    hb.Append(kv.Key).Append(": ").Append(kv.Value).Append("\r\n");
                }
            }
            hb.Append("Connection: ").Append(keepAlive ? "keep-alive" : "close").Append("\r\n\r\n");
            byte[] hdrBytes = Encoding.ASCII.GetBytes(hb.ToString());
            ns.Write(hdrBytes, 0, hdrBytes.Length);
            if (payload.Length > 0) ns.Write(payload, 0, payload.Length);
            ns.Flush();
        }

        private static byte[] ReadHeaderBlock(NetworkStream ns)
        {
            MemoryStream ms = new MemoryStream();
            int state = 0;
            while (ms.Length < 65536)
            {
                int b = ns.ReadByte();
                if (b < 0) return ms.Length == 0 ? null : ms.ToArray();
                ms.WriteByte((byte)b);
                if (b == '\r') state = (state == 2) ? 3 : 1;
                else if (b == '\n')
                {
                    if (state == 1) state = 2;
                    else if (state == 3) return ms.ToArray();
                    else state = 0;
                }
                else state = 0;
            }
            return null;
        }

        private static byte[] ReadExactBytes(NetworkStream ns, int len)
        {
            byte[] buf = new byte[len];
            int off = 0;
            while (off < len)
            {
                int r = ns.Read(buf, off, len - off);
                if (r <= 0) throw new EndOfStreamException();
                off += r;
            }
            return buf;
        }

        private static void ReadExactToFile(NetworkStream ns, long len, string path)
        {
            using (FileStream fs = File.Create(path))
            {
                byte[] buf = new byte[65536];
                long rem = len;
                while (rem > 0)
                {
                    int r = ns.Read(buf, 0, (int)Math.Min(buf.Length, rem));
                    if (r <= 0) throw new EndOfStreamException();
                    fs.Write(buf, 0, r);
                    rem -= r;
                }
            }
        }

        private static void ReadChunkedBodyToFile(NetworkStream ns, string path)
        {
            using (FileStream fs = File.Create(path))
            {
                while (true)
                {
                    string szLine = ReadAsciiLine(ns);
                    if (szLine == null) throw new EndOfStreamException();
                    int semi = szLine.IndexOf(';');
                    if (semi >= 0) szLine = szLine.Substring(0, semi);
                    int chunkLen = int.Parse(szLine.Trim(), NumberStyles.HexNumber, CultureInfo.InvariantCulture);
                    if (chunkLen == 0)
                    {
                        while (true)
                        {
                            string tr = ReadAsciiLine(ns);
                            if (string.IsNullOrEmpty(tr)) break;
                        }
                        break;
                    }
                    byte[] buf = new byte[Math.Min(65536, chunkLen)];
                    int rem = chunkLen;
                    while (rem > 0)
                    {
                        int r = ns.Read(buf, 0, Math.Min(buf.Length, rem));
                        if (r <= 0) throw new EndOfStreamException();
                        fs.Write(buf, 0, r);
                        rem -= r;
                    }
                    ReadAsciiLine(ns);
                }
            }
        }

        private static string ReadAsciiLine(NetworkStream ns)
        {
            StringBuilder sb = new StringBuilder();
            while (sb.Length < 4096)
            {
                int b = ns.ReadByte();
                if (b < 0) return sb.Length == 0 ? null : sb.ToString();
                if (b == '\n') break;
                if (b != '\r') sb.Append((char)b);
            }
            return sb.ToString();
        }

        private static byte[] ReadAllBytes(Stream s)
        {
            if (s == null) return new byte[0];
            using (MemoryStream ms = new MemoryStream())
            {
                s.CopyTo(ms);
                return ms.ToArray();
            }
        }

        private static long DateTimeOffsetToUnix(DateTimeOffset dto)
        {
            DateTimeOffset epoch = new DateTimeOffset(1970, 1, 1, 0, 0, 0, TimeSpan.Zero);
            return (long)(dto.ToUniversalTime() - epoch).TotalSeconds;
        }

        private static DateTime UnixToUtc(long unixSec)
        {
            return new DateTime(1970, 1, 1, 0, 0, 0, DateTimeKind.Utc).AddSeconds(unixSec);
        }

        private static string DetectMime(string filename)
        {
            string ext = Path.GetExtension(filename ?? "").TrimStart('.').ToLowerInvariant();
            switch (ext)
            {
                case "pdf": return "application/pdf";
                case "txt": return "text/plain; charset=utf-8";
                case "json": return "application/json; charset=utf-8";
                case "xml": return "application/xml; charset=utf-8";
                case "zip": return "application/zip";
                case "step":
                case "stp": return "application/step";
                case "dxf": return "image/vnd.dxf";
                case "dwg": return "application/acad";
                case "png": return "image/png";
                case "jpg":
                case "jpeg": return "image/jpeg";
                case "mp4": return "video/mp4";
                default: return "application/octet-stream";
            }
        }

        private static void PruneStaleCache(TimeSpan maxAge, long maxTotalBytes)
        {
            try
            {
                DirectoryInfo di = new DirectoryInfo(BlobDir);
                if (!di.Exists) return;
                FileInfo[] bins = di.GetFiles("*.bin");
                long total = 0;
                DateTime cutoff = DateTime.UtcNow - maxAge;
                List<FileInfo> kept = new List<FileInfo>();
                for (int i = 0; i < bins.Length; i++)
                {
                    if (bins[i].LastAccessTimeUtc < cutoff && bins[i].LastWriteTimeUtc < cutoff)
                    {
                        try
                        {
                            string mp = Path.ChangeExtension(bins[i].FullName, ".json");
                            bins[i].Delete();
                            if (File.Exists(mp)) File.Delete(mp);
                        }
                        catch { }
                    }
                    else
                    {
                        total += bins[i].Length;
                        kept.Add(bins[i]);
                    }
                }
                if (total > maxTotalBytes)
                {
                    kept.Sort(delegate(FileInfo a, FileInfo b) { return a.LastAccessTimeUtc.CompareTo(b.LastAccessTimeUtc); });
                    for (int i = 0; i < kept.Count && total > maxTotalBytes; i++)
                    {
                        try
                        {
                            total -= kept[i].Length;
                            string mp = Path.ChangeExtension(kept[i].FullName, ".json");
                            kept[i].Delete();
                            if (File.Exists(mp)) File.Delete(mp);
                        }
                        catch { }
                    }
                }
            }
            catch { }
        }

        private static void Log(string msg)
        {
            lock (LogLock)
            {
                try
                {
                    if (File.Exists(LogPath) && new FileInfo(LogPath).Length > 262144)
                    {
                        File.WriteAllText(LogPath, "", Encoding.UTF8);
                    }
                    File.AppendAllText(LogPath, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss ") + msg + Environment.NewLine, Encoding.UTF8);
                }
                catch { }
            }
        }
    }
}
