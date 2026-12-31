#!/mnt/ext/opt/Python/bin/python
# -*- coding: utf-8 -*-
"""
ServLynx QNAP Native Bridge Agent (Python 2.7 - roda direto no QNAP TS-231P)
Conecta o QNAP NAS diretamente ao portal https://servlynx.lynxems.com.br
"""
from __future__ import print_function
import os
import sys
import json
import time
import shutil
import zipfile
import tarfile
import gzip
import stat
import uuid
import glob
import mimetypes
import subprocess
import re
import fcntl
import threading
import hashlib
try:
    import pwd
except ImportError:
    pwd = None

try:
    import urllib2 as url_req
except ImportError:
    import urllib.request as url_req

try:
    import Queue as queue_mod
except ImportError:
    import queue as queue_mod

try:
    from urllib import quote as urlquote
except ImportError:
    from urllib.parse import quote as urlquote

def _load_local_secret(key, default=""):
    val = os.environ.get(key)
    if val:
        return val
    try:
        sec_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "secrets.json")
        if os.path.exists(sec_path):
            with open(sec_path, "r") as f:
                data = json.load(f)
            if isinstance(data, dict) and data.get(key):
                return str(data.get(key))
    except Exception:
        pass
    return default


BASE_SHARE_DIR = "/share/CACHEDEV1_DATA"
API_URL = os.environ.get("SERVLYNX_API_URL", "https://servlynx.lynxems.com.br/api.php")
BRIDGE_SECRET = _load_local_secret("SERVLYNX_BRIDGE_SECRET")
AGENT_ID = "qnap-native-NAS09534B"
CURL_BIN = "/sbin/curl" if os.path.exists("/sbin/curl") else "curl"

HIDDEN_SYSTEM_NAMES = set([
    "aquota.user", "lost+found", ".@app_center", ".@backup_config",
    ".@backup_qbox", ".@qmariadb", ".@qmonitor", ".@qsync", ".antivirus",
    ".appDB", ".idmap", ".ldapdb", ".locks", ".log", ".nc", ".php_session",
    ".php_session_sys", ".qbox", ".qpkg", ".samba", ".servlynx", ".spool",
    ".swap", ".system", ".team_folder", ".torrent", ".versioning"
])


_LOG_LOCK = threading.Lock()
_ADMIN_MUTEX = threading.Lock()
_STATE_PUSH_LOCK = threading.Lock()
_ADMIN_MUTATE_ACTIONS = set([
    "create_share", "create_private_share", "delete_share", "set_share_access",
    "create_qnap_user", "change_qnap_password", "delete_qnap_user",
    "set_qnap_user_access", "syncthing_pair_device", "syncthing_unpair_device"
])
_HEAVY_ACTIONS = set([
    "upload_pull", "download_push", "copy", "move",
    "delete", "search", "compress_archive", "extract_archive"
])


def log(msg):
    ts = time.strftime("%Y-%m-%d %H:%M:%S")
    with _LOG_LOCK:
        print("[%s] %s" % (ts, msg))
        sys.stdout.flush()


def b_str(s):
    if isinstance(s, unicode):
        return s.encode("utf-8")
    return str(s)


def u_str(s):
    if isinstance(s, unicode):
        return s
    return str(s).decode("utf-8", "replace")


def safe_join(rel_path):
    rel = b_str(rel_path or "/").replace("\\", "/")
    parts = [p for p in rel.split("/") if p and p != "."]
    clean = []
    for p in parts:
        if p == "..":
            if clean:
                clean.pop()
        else:
            clean.append(p)
    full = os.path.realpath(os.path.join(BASE_SHARE_DIR, *clean))
    base_real = os.path.realpath(BASE_SHARE_DIR)
    if full != base_real and not full.startswith(base_real + os.sep):
        raise ValueError("Caminho fora do volume permitido")
    if clean:
        share_real = os.path.realpath(os.path.join(BASE_SHARE_DIR, clean[0]))
        if share_real != base_real and not share_real.startswith(base_real + os.sep):
            raise ValueError("Compartilhamento fora do volume permitido")
        if full != share_real and not full.startswith(share_real + os.sep):
            raise ValueError("Caminho escapa da pasta raiz do compartilhamento")
    return full, "/" + "/".join([u_str(x) for x in clean])


def _normalize_deny_paths(deny_paths):
    out = []
    for d in (deny_paths or []):
        parts = [p for p in u_str(d).replace("\\", "/").split("/") if p and p != "."]
        if parts:
            out.append("/" + "/".join(parts))
    return out


def _is_rel_denied(rel_norm, deny_set):
    if not deny_set:
        return False
    rn = u_str(rel_norm).rstrip("/") or "/"
    for d in deny_set:
        if rn == d or rn.startswith(d + "/"):
            return True
    return False


def _has_denied_descendant(rel_norm, deny_set):
    if not deny_set:
        return False
    rn = u_str(rel_norm).rstrip("/") or "/"
    prefix = "/" if rn == "/" else (rn + "/")
    for d in deny_set:
        if d == rn or d.startswith(prefix):
            return True
    return False


def human_size(n):
    try:
        n = float(n)
    except Exception:
        return "0 B"
    for u in ["B", "KB", "MB", "GB", "TB"]:
        if n < 1024.0 or u == "TB":
            if u == "B":
                return "%d B" % int(n)
            return "%.2f %s" % (n, u)
        n /= 1024.0
    return "0 B"


def run_cmd(cmd_list, input_data=None):
    p = subprocess.Popen(
        cmd_list,
        stdin=subprocess.PIPE if input_data is not None else None,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE
    )
    out, err = p.communicate(input=input_data)
    return p.returncode, out.decode("utf-8", "replace"), err.decode("utf-8", "replace")


def curl_json(route, payload=None, query="", timeout=20):
    url = "%s?route=%s%s" % (API_URL, urlquote(route), ("&" + query) if query else "")
    cmd = [
        CURL_BIN, "-sk", "--max-time", str(timeout),
        "-H", "X-Bridge-Secret: " + BRIDGE_SECRET
    ]
    if payload is not None:
        cmd += ["-X", "POST", "-H", "Content-Type: application/json", "--data-binary", "@-"]
        data_bytes = json.dumps(payload).encode("utf-8")
    else:
        data_bytes = None
    cmd.append(url)
    rc, out, err = run_cmd(cmd, input_data=data_bytes)
    if rc != 0:
        raise RuntimeError("curl failed (%s): %s" % (rc, err.strip()))
    return json.loads(out)


def mode_str(st_mode, is_dir):
    perms = ""
    for shift in (6, 3, 0):
        v = (st_mode >> shift) & 7
        perms += ("r" if v & 4 else "-") + ("w" if v & 2 else "-") + ("x" if v & 1 else "-")
    return ("d" if is_dir else "-") + perms


def parse_smb_token_list(raw_val):
    tokens = []
    if not raw_val:
        return tokens
    raw = raw_val.strip()
    if "," in raw or '"' in raw or "'" in raw:
        parts = raw.split(",")
    else:
        parts = raw.split()
    for part in parts:
        t = part.strip()
        if not t:
            continue
        if t.startswith('@"') and t.endswith('"'):
            t = "@" + t[2:-1].strip()
        elif t.startswith("@'") and t.endswith("'"):
            t = "@" + t[2:-1].strip()
        elif (t.startswith('"') and t.endswith('"')) or (t.startswith("'") and t.endswith("'")):
            t = t[1:-1].strip()
        if t and t not in tokens:
            tokens.append(t)
    return tokens


def parse_smb_shares():
    shares = {}
    conf = "/etc/config/smb.conf"
    if not os.path.exists(conf):
        return shares
    cur = None
    try:
        with open(conf, "r") as f:
            for line in f:
                s = line.strip()
                if s.startswith("[") and s.endswith("]"):
                    sec = s[1:-1].strip()
                    if sec.lower() not in ("global", "printers", "homes", "home"):
                        cur = sec
                        shares[cur] = {
                            "name": cur,
                            "comment": "",
                            "path": "",
                            "public": "",
                            "valid_users": [],
                            "write_list": [],
                            "read_list": [],
                            "invalid_users": []
                        }
                    else:
                        cur = None
                elif cur and "=" in s:
                    k, v = [x.strip() for x in s.split("=", 1)]
                    kl = k.lower()
                    if kl == "comment":
                        shares[cur]["comment"] = v
                    elif kl == "path":
                        shares[cur]["path"] = v
                    elif kl == "public":
                        shares[cur]["public"] = v.lower()
                    elif kl == "valid users":
                        shares[cur]["valid_users"] = parse_smb_token_list(v)
                    elif kl == "write list":
                        shares[cur]["write_list"] = parse_smb_token_list(v)
                    elif kl == "read list":
                        shares[cur]["read_list"] = parse_smb_token_list(v)
                    elif kl == "invalid users":
                        shares[cur]["invalid_users"] = parse_smb_token_list(v)
    except Exception:
        pass
    return shares


def list_dir(payload):
    full, norm = safe_join(payload.get("path", "/"))
    show_hidden = bool(payload.get("show_hidden", False))
    if not os.path.isdir(full):
        return {"ok": False, "error": "Pasta nao encontrada: " + norm}

    smb_shares = parse_smb_shares() if norm == "/" else {}
    items = []
    for name in sorted(os.listdir(full)):
        if norm == "/" and not show_hidden:
            if name.startswith(".") or name in HIDDEN_SYSTEM_NAMES:
                continue
        elif not show_hidden and name.startswith("."):
            continue
        p = os.path.join(full, name)
        try:
            st = os.lstat(p)
        except Exception:
            continue
        is_dir = os.path.isdir(p)
        uname = u_str(name)
        ext = "" if is_dir else (os.path.splitext(uname)[1].lstrip(".").lower())
        item_rel = (u"" if norm == "/" else norm) + u"/" + uname
        items.append({
            "name": uname,
            "path": item_rel,
            "is_dir": is_dir,
            "is_share": (norm == "/" and is_dir and (uname in smb_shares or not uname.startswith("."))),
            "ext": ext,
            "size": 0 if is_dir else int(st.st_size),
            "mtime": int(st.st_mtime),
            "mode": mode_str(st.st_mode, is_dir)
        })
    return {"ok": True, "path": norm, "items": items}


def register_samba_share(name, comment="Pasta criada pelo ServLynx"):
    name_b = b_str(name)
    comment_b = b_str(comment)
    target_dir = os.path.join(BASE_SHARE_DIR, name_b)
    if not os.path.exists(target_dir):
        os.makedirs(target_dir, 0o770)
    os.chmod(target_dir, 0o770)
    link_path = os.path.join("/share", name_b)
    if not os.path.exists(link_path):
        try:
            os.symlink(target_dir, link_path)
        except Exception:
            pass
    if os.path.exists("/sbin/setcfg"):
        conf = "/etc/config/smb.conf"
        cmds = [
            ["/sbin/setcfg", name_b, "comment", comment_b, "-f", conf],
            ["/sbin/setcfg", name_b, "path", target_dir, "-f", conf],
            ["/sbin/setcfg", name_b, "browsable", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "oplocks", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "writable", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "public", "no", "-f", conf],
            ["/sbin/setcfg", name_b, "valid users", '"root","admin"', "-f", conf],
            ["/sbin/setcfg", name_b, "write list", '"admin"', "-f", conf],
            ["/sbin/setcfg", name_b, "inherit permissions", "yes", "-f", conf]
        ]
        for c in cmds:
            run_cmd(c)
        _reload_smb()


def handle_mkdir(payload):
    parent_full, parent_norm = safe_join(payload.get("path", "/"))
    name_b = b_str(payload.get("name") or "").strip()
    if not name_b or "/" in name_b or "\\" in name_b:
        return {"ok": False, "error": "Nome de pasta invalido"}
    target = os.path.join(parent_full, name_b)
    if os.path.exists(target):
        return {"ok": False, "error": "Ja existe uma pasta ou arquivo com este nome"}
    os.makedirs(target, 0o770)
    os.chmod(target, 0o770)
    if parent_norm == "/" and payload.get("register_share"):
        register_samba_share(name_b)
    return {"ok": True, "path": (u"" if parent_norm == "/" else parent_norm) + u"/" + u_str(name_b)}


def handle_touch(payload):
    parent_full, parent_norm = safe_join(payload.get("path", "/"))
    name_b = b_str(payload.get("name") or "").strip()
    content = payload.get("content", "")
    if not name_b or "/" in name_b or "\\" in name_b:
        return {"ok": False, "error": "Nome invalido"}
    target = os.path.join(parent_full, name_b)
    with open(target, "wb") as f:
        f.write(b_str(content))
    return {"ok": True}


def handle_rename(payload):
    src_full, src_norm = safe_join(payload.get("path", ""))
    new_name_b = b_str(payload.get("new_name") or "").strip()
    if not os.path.exists(src_full) or not new_name_b or "/" in new_name_b:
        return {"ok": False, "error": "Origem ou novo nome invalido"}
    dst_full = os.path.join(os.path.dirname(src_full), new_name_b)
    if os.path.exists(dst_full):
        return {"ok": False, "error": "Ja existe um item com esse nome"}
    os.rename(src_full, dst_full)
    return {"ok": True}


def handle_copy_or_move(action, payload):
    dest_full, dest_norm = safe_join(payload.get("dest", "/"))
    if not os.path.isdir(dest_full):
        return {"ok": False, "error": "Pasta de destino invalida"}
    deny_set = _normalize_deny_paths(payload.get("deny_paths"))
    if _is_rel_denied(dest_norm, deny_set):
        return {"ok": False, "error": "Pasta de destino com acesso restrito"}
    for s in payload.get("sources", []):
        src_full, src_norm = safe_join(s)
        if not os.path.exists(src_full):
            continue
        if _has_denied_descendant(src_norm, deny_set):
            return {"ok": False, "error": "Pasta contem subpastas com acesso restrito"}
        dst = os.path.join(dest_full, os.path.basename(src_full))
        if action == "copy":
            if os.path.isdir(src_full):
                if os.path.exists(dst):
                    dst = dst + "_copia"
                shutil.copytree(src_full, dst)
            else:
                shutil.copy2(src_full, dst)
        else:
            shutil.move(src_full, dst)
    return {"ok": True}


def handle_delete(payload):
    for p in payload.get("paths", []):
        full, norm = safe_join(p)
        if norm == "/" or not os.path.exists(full):
            continue
        if os.path.isdir(full):
            shutil.rmtree(full)
        else:
            os.remove(full)
    return {"ok": True}


MAX_ARCHIVE_FILES = 25000
MAX_ARCHIVE_BYTES = 4 * 1024 * 1024 * 1024


def _decode_archive_name(raw_name):
    if isinstance(raw_name, unicode):
        return raw_name
    s = str(raw_name)
    for enc in ("utf-8", "cp850", "cp1252", "latin-1"):
        try:
            return s.decode(enc)
        except Exception:
            continue
    return u_str(s)


def _sanitize_archive_rel(raw_name):
    txt = _decode_archive_name(raw_name).replace("\\", "/").strip("\x00")
    if not txt or "\x00" in txt:
        return None
    if len(txt) >= 2 and txt[1] == ":" and txt[0].isalpha():
        return None
    parts = [p for p in txt.split("/") if p and p != "."]
    if not parts:
        return None
    for p in parts:
        if p == ".." or p.startswith(".slx_"):
            return None
    return parts


def _archive_stem_name(filename_u):
    low = filename_u.lower()
    for suf in (".tar.gz", ".tar.bz2", ".tar.xz"):
        if low.endswith(suf) and len(filename_u) > len(suf):
            return filename_u[:-len(suf)]
    stem, _ = os.path.splitext(filename_u)
    return stem or filename_u


def _archive_ext(filename_u):
    low = filename_u.lower()
    for suf in ("tar.gz", "tar.bz2", "tar.xz"):
        if low.endswith("." + suf):
            return suf
    return os.path.splitext(low)[1].lstrip(".")


def _find_archive_bin(names):
    search_dirs = []
    env_path = os.environ.get("PATH", "")
    if env_path:
        search_dirs.extend([d for d in env_path.split(":") if d])
    search_dirs.extend([
        "/usr/local/sbin", "/usr/local/bin", "/usr/sbin", "/usr/bin",
        "/sbin", "/bin", "/opt/bin", "/opt/sbin",
        "/mnt/ext/usr/bin", "/mnt/ext/usr/local/bin", "/mnt/ext/opt/bin"
    ])
    for pattern in ("/share/CACHEDEV1_DATA/.qpkg/*/bin", "/share/CACHEDEV1_DATA/.qpkg/*/sbin", "/share/CACHEDEV1_DATA/.qpkg/*/usr/bin"):
        search_dirs.extend(glob.glob(pattern))
    seen = set()
    for n in names:
        for d in search_dirs:
            if not d or (d, n) in seen:
                continue
            seen.add((d, n))
            cand = os.path.join(d, n)
            if os.path.isfile(cand) and os.access(cand, os.X_OK):
                return cand
    return None


def _check_disk_space_ok(path_b, needed_bytes):
    try:
        sv = os.statvfs(path_b)
        avail = int(sv.f_bavail) * int(sv.f_frsize)
        return avail >= (int(needed_bytes) + 64 * 1024 * 1024)
    except Exception:
        return True


def _ensure_dir_safe(dir_b, root_real):
    if not os.path.exists(dir_b):
        os.makedirs(dir_b, 0o770)
    real_d = os.path.realpath(dir_b)
    if real_d != root_real and not real_d.startswith(root_real + os.sep):
        raise ValueError("Destino fora da pasta permitida")
    return real_d


def _move_validated_stage(stage_b, dest_real, dest_norm, deny_set, overwrite):
    files_moved = 0
    dirs_created = 0
    total_bytes = 0
    for root, dirs, files in os.walk(stage_b, followlinks=False):
        rel = os.path.relpath(root, stage_b)
        rel_parts = [] if rel in (".", "") else _sanitize_archive_rel(u_str(rel))
        if rel_parts is None:
            raise ValueError("Caminho invalido dentro do arquivo compactado")
        valid_dirs = []
        for d in dirs:
            sp = os.path.join(root, d)
            if os.path.islink(sp):
                continue
            dp = _sanitize_archive_rel(u_str(d))
            if not dp or len(dp) != 1:
                continue
            cand_norm = dest_norm.rstrip("/") + "/" + "/".join(rel_parts + dp)
            if _is_rel_denied(cand_norm, deny_set):
                continue
            valid_dirs.append(d)
            out_dir = os.path.join(dest_real, *[b_str(x) for x in (rel_parts + dp)])
            if not os.path.exists(out_dir):
                os.makedirs(out_dir, 0o770)
                os.chmod(out_dir, 0o770)
                dirs_created += 1
            elif os.path.islink(out_dir) or not os.path.isdir(out_dir):
                if overwrite:
                    if os.path.islink(out_dir) or os.path.isfile(out_dir):
                        os.remove(out_dir)
                    os.makedirs(out_dir, 0o770)
                    dirs_created += 1
        dirs[:] = valid_dirs

        for fn in files:
            sp = os.path.join(root, fn)
            if os.path.islink(sp):
                continue
            fp_parts = _sanitize_archive_rel(u_str(fn))
            if not fp_parts or len(fp_parts) != 1:
                continue
            cand_norm = dest_norm.rstrip("/") + "/" + "/".join(rel_parts + fp_parts)
            if _is_rel_denied(cand_norm, deny_set):
                continue
            parent_b = dest_real if not rel_parts else os.path.join(dest_real, *[b_str(x) for x in rel_parts])
            _ensure_dir_safe(parent_b, dest_real)
            out_file = os.path.join(parent_b, b_str(fp_parts[0]))
            if os.path.exists(out_file) or os.path.islink(out_file):
                if not overwrite:
                    continue
                if os.path.isdir(out_file) and not os.path.islink(out_file):
                    shutil.rmtree(out_file)
                else:
                    os.remove(out_file)
            fsize = os.path.getsize(sp)
            files_moved += 1
            total_bytes += fsize
            if files_moved > MAX_ARCHIVE_FILES or total_bytes > MAX_ARCHIVE_BYTES:
                raise ValueError("Arquivo compactado excede o limite de seguranca (%d arquivos / 4 GB)" % MAX_ARCHIVE_FILES)
            shutil.move(sp, out_file)
            try:
                os.chmod(out_file, 0o664)
            except Exception:
                pass
    return files_moved, dirs_created, total_bytes


def handle_compress_archive(payload):
    sources = payload.get("sources") or []
    if not isinstance(sources, list) or not sources:
        return {"ok": False, "error": "Nenhum arquivo ou pasta selecionado"}
    dest_dir_full, dest_dir_norm = safe_join(payload.get("dest_dir", "/"))
    if dest_dir_norm == "/" or not os.path.isdir(dest_dir_full):
        return {"ok": False, "error": "Pasta de destino invalida para compactacao"}
    deny_set = _normalize_deny_paths(payload.get("deny_paths"))
    if _is_rel_denied(dest_dir_norm, deny_set):
        return {"ok": False, "error": "Pasta de destino com acesso restrito"}

    fmt = str(payload.get("format") or "zip").lower().strip()
    if fmt not in ("zip", "tar.gz", "tgz", "7z"):
        fmt = "zip"
    if fmt == "tgz":
        fmt = "tar.gz"

    raw_name = u_str(payload.get("archive_name") or "").strip()
    raw_name = re.sub(r'[\\/:*?"<>|]+', '_', raw_name)
    if not raw_name or raw_name in (".", ".."):
        return {"ok": False, "error": "Nome do arquivo compactado invalido"}

    ext_suffix = ".tar.gz" if fmt == "tar.gz" else ("." + fmt)
    if not raw_name.lower().endswith(ext_suffix) and not (fmt == "tar.gz" and raw_name.lower().endswith(".tgz")):
        raw_name = raw_name + ext_suffix

    out_rel = dest_dir_norm.rstrip("/") + "/" + raw_name
    out_full, out_norm = safe_join(out_rel)
    if _is_rel_denied(out_norm, deny_set):
        return {"ok": False, "error": "Destino com acesso restrito"}

    overwrite = bool(payload.get("overwrite"))
    if os.path.exists(out_full):
        if os.path.isdir(out_full):
            return {"ok": False, "error": "Ja existe uma pasta com esse nome no destino"}
        if not overwrite:
            return {"ok": False, "error": "Ja existe um arquivo com o nome '%s'" % raw_name}

    src_list = []
    for s in sources:
        sf, sn = safe_join(s)
        if sn == "/" or not os.path.exists(sf):
            return {"ok": False, "error": "Item nao encontrado: " + u_str(s)}
        if _has_denied_descendant(sn, deny_set) or _is_rel_denied(sn, deny_set):
            return {"ok": False, "error": "O item contem subpastas com acesso restrito"}
        src_list.append((sf, sn))

    tmp_path = os.path.join(dest_dir_full, b_str(".slx_tmp_" + uuid.uuid4().hex[:10] + ext_suffix))
    files_added = 0
    total_raw_bytes = 0
    try:
        if fmt == "7z":
            bin_7z = _find_archive_bin(["7za", "7z", "7zz"])
            if not bin_7z:
                return {"ok": False, "needs_gateway_fallback": True, "error": "Compactador 7z nao encontrado no QNAP"}
            common_parent = os.path.dirname(src_list[0][0])
            for sf, _ in src_list:
                if os.path.dirname(sf) != common_parent:
                    common_parent = None
                    break
            if not common_parent:
                return {"ok": False, "error": "Todos os itens devem estar na mesma pasta base"}
            rel_names = [os.path.basename(sf) for sf, _ in src_list]
            p = subprocess.Popen(
                [bin_7z, "a", "-t7z", "-y", tmp_path] + rel_names,
                cwd=common_parent, stdout=subprocess.PIPE, stderr=subprocess.PIPE
            )
            _, err = p.communicate()
            if p.returncode != 0 or not os.path.isfile(tmp_path):
                return {"ok": False, "error": "Falha ao compactar em 7z: " + err.decode("utf-8", "replace")}
            files_added = len(src_list)
        elif fmt == "zip":
            zf = zipfile.ZipFile(tmp_path, "w", zipfile.ZIP_DEFLATED, allowZip64=True)
            try:
                for sf, sn in src_list:
                    base_name = os.path.basename(sf)
                    if os.path.isfile(sf) and not os.path.islink(sf):
                        if os.path.realpath(sf) == os.path.realpath(out_full):
                            continue
                        zf.write(sf, base_name)
                        files_added += 1
                        total_raw_bytes += os.path.getsize(sf)
                    elif os.path.isdir(sf):
                        zf.writestr(base_name + "/", "")
                        for root, dirs, files in os.walk(sf, followlinks=False):
                            dirs[:] = [
                                d for d in dirs
                                if not d.startswith(".slx_tmp_") and not d.startswith(".slx_stage_")
                                and d not in HIDDEN_SYSTEM_NAMES and not os.path.islink(os.path.join(root, d))
                            ]
                            rel_root = os.path.relpath(root, os.path.dirname(sf))
                            for d in dirs:
                                zf.writestr(os.path.join(rel_root, d).replace("\\", "/") + "/", "")
                            for fn in files:
                                if fn.startswith(".slx_tmp_"):
                                    continue
                                fp = os.path.join(root, fn)
                                if os.path.islink(fp):
                                    continue
                                if os.path.realpath(fp) == os.path.realpath(out_full):
                                    continue
                                arc = os.path.join(rel_root, fn).replace("\\", "/")
                                zf.write(fp, arc)
                                files_added += 1
                                try:
                                    total_raw_bytes += os.path.getsize(fp)
                                except Exception:
                                    pass
                                if files_added > MAX_ARCHIVE_FILES:
                                    raise ValueError("Limite maximo de %d arquivos excedido" % MAX_ARCHIVE_FILES)
            finally:
                zf.close()
        else:
            tf = tarfile.open(tmp_path, "w:gz")
            try:
                for sf, sn in src_list:
                    base_name = os.path.basename(sf)
                    if os.path.isfile(sf) and not os.path.islink(sf):
                        if os.path.realpath(sf) == os.path.realpath(out_full):
                            continue
                        tf.add(sf, arcname=base_name, recursive=False)
                        files_added += 1
                    elif os.path.isdir(sf):
                        for root, dirs, files in os.walk(sf, followlinks=False):
                            dirs[:] = [
                                d for d in dirs
                                if not d.startswith(".slx_tmp_") and not d.startswith(".slx_stage_")
                                and d not in HIDDEN_SYSTEM_NAMES and not os.path.islink(os.path.join(root, d))
                            ]
                            rel_root = os.path.relpath(root, os.path.dirname(sf))
                            tf.add(root, arcname=rel_root.replace("\\", "/"), recursive=False)
                            for fn in files:
                                if fn.startswith(".slx_tmp_"):
                                    continue
                                fp = os.path.join(root, fn)
                                if os.path.islink(fp) or os.path.realpath(fp) == os.path.realpath(out_full):
                                    continue
                                arc = os.path.join(rel_root, fn).replace("\\", "/")
                                tf.add(fp, arcname=arc, recursive=False)
                                files_added += 1
                                if files_added > MAX_ARCHIVE_FILES:
                                    raise ValueError("Limite maximo de %d arquivos excedido" % MAX_ARCHIVE_FILES)
            finally:
                tf.close()

        if files_added == 0:
            raise ValueError("Nenhum arquivo encontrado para compactar")
        try:
            os.chmod(tmp_path, 0o664)
        except Exception:
            pass
        if os.path.exists(out_full):
            os.remove(out_full)
        os.rename(tmp_path, out_full)
        final_size = os.path.getsize(out_full)
        return {
            "ok": True,
            "mode": "qnap_native",
            "path": out_norm,
            "name": raw_name,
            "size": int(final_size),
            "size_human": human_size(final_size),
            "files_count": files_added
        }
    except Exception as exc:
        return {"ok": False, "error": u_str(str(exc))}
    finally:
        if os.path.exists(tmp_path):
            try:
                os.remove(tmp_path)
            except Exception:
                pass


def handle_extract_archive(payload):
    arch_full, arch_norm = safe_join(payload.get("path", ""))
    if arch_norm == "/" or not os.path.isfile(arch_full):
        return {"ok": False, "error": "Arquivo compactado nao encontrado"}

    deny_set = _normalize_deny_paths(payload.get("deny_paths"))
    if _is_rel_denied(arch_norm, deny_set):
        return {"ok": False, "error": "Acesso negado ao arquivo selecionado"}

    mode = str(payload.get("mode") or "subfolder").lower().strip()
    if mode not in ("subfolder", "here"):
        mode = "subfolder"
    overwrite = bool(payload.get("overwrite", True))

    arch_name = u_str(os.path.basename(arch_full))
    ext = _archive_ext(arch_name)
    default_parent_norm = "/" + "/".join([x for x in arch_norm.strip("/").split("/")[:-1]])
    req_dest = payload.get("dest_dir") or default_parent_norm
    base_dest_full, base_dest_norm = safe_join(req_dest)
    if base_dest_norm == "/" or not os.path.isdir(base_dest_full):
        return {"ok": False, "error": "Pasta de destino invalida"}
    if _is_rel_denied(base_dest_norm, deny_set):
        return {"ok": False, "error": "Pasta de destino com acesso restrito"}

    if mode == "subfolder":
        sub_name = u_str(payload.get("subfolder_name") or _archive_stem_name(arch_name)).strip()
        sub_name = re.sub(r'[\\/:*?"<>|]+', '_', sub_name)
        if not sub_name or sub_name in (".", ".."):
            return {"ok": False, "error": "Nome de subpasta invalido"}
        target_rel = base_dest_norm.rstrip("/") + "/" + sub_name
        target_full, target_norm = safe_join(target_rel)
        if _is_rel_denied(target_norm, deny_set) or _has_denied_descendant(target_norm, deny_set):
            return {"ok": False, "error": "Destino com acesso restrito"}
        if not os.path.exists(target_full):
            os.makedirs(target_full, 0o770)
            os.chmod(target_full, 0o770)
        elif not os.path.isdir(target_full):
            return {"ok": False, "error": "Ja existe um arquivo com o mesmo nome da subpasta destino"}
    else:
        target_full = base_dest_full
        target_norm = base_dest_norm
        if _has_denied_descendant(target_norm, deny_set):
            return {"ok": False, "error": "A pasta de destino contem subpastas com acesso restrito"}

    target_real = os.path.realpath(target_full)
    if not _check_disk_space_ok(target_real, os.path.getsize(arch_full)):
        return {"ok": False, "error": "Espaco em disco insuficiente no QNAP"}

    files_extracted = 0
    dirs_created = 0
    total_bytes = 0
    stage_dir = None

    try:
        if ext == "zip":
            try:
                zf = zipfile.ZipFile(arch_full, "r")
                infos = zf.infolist()
                declared_bytes = sum([max(0, int(zi.file_size)) for zi in infos])
                if len(infos) > MAX_ARCHIVE_FILES or declared_bytes > MAX_ARCHIVE_BYTES:
                    zf.close()
                    return {"ok": False, "error": "Arquivo ZIP excede limite de seguranca"}
                if not _check_disk_space_ok(target_real, declared_bytes):
                    zf.close()
                    return {"ok": False, "error": "Espaco em disco insuficiente no QNAP"}
                for zi in infos:
                    if ((zi.external_attr >> 16) & 0o170000) == 0o120000:
                        continue
                    parts = _sanitize_archive_rel(zi.filename)
                    if not parts:
                        continue
                    rel_norm = target_norm.rstrip("/") + "/" + "/".join(parts)
                    if _is_rel_denied(rel_norm, deny_set):
                        continue
                    is_dir = zi.filename.replace("\\", "/").endswith("/")
                    b_parts = [b_str(x) for x in parts]
                    if is_dir:
                        out_d = os.path.join(target_real, *b_parts)
                        if not os.path.exists(out_d):
                            os.makedirs(out_d, 0o770)
                            os.chmod(out_d, 0o770)
                            dirs_created += 1
                        _ensure_dir_safe(out_d, target_real)
                    else:
                        parent_d = target_real if len(b_parts) == 1 else os.path.join(target_real, *b_parts[:-1])
                        if not os.path.exists(parent_d):
                            os.makedirs(parent_d, 0o770)
                            dirs_created += 1
                        parent_real = _ensure_dir_safe(parent_d, target_real)
                        out_f = os.path.join(parent_real, b_parts[-1])
                        if os.path.exists(out_f) and not overwrite:
                            continue
                        total_bytes += int(zi.file_size)
                        files_extracted += 1
                        if files_extracted > MAX_ARCHIVE_FILES or total_bytes > MAX_ARCHIVE_BYTES:
                            raise ValueError("Limite de seguranca excedido ao extrair")
                        with zf.open(zi, "r") as src_f, open(out_f, "wb") as dst_f:
                            shutil.copyfileobj(src_f, dst_f, 65536)
                        try:
                            os.chmod(out_f, 0o664)
                        except Exception:
                            pass
                zf.close()
                return {
                    "ok": True,
                    "mode": "qnap_native",
                    "dest": target_norm,
                    "extracted_files": files_extracted,
                    "dirs_created": dirs_created,
                    "size": total_bytes
                }
            except NotImplementedError:
                pass
            except RuntimeError as rerr:
                if "encrypted" in str(rerr).lower():
                    return {"ok": False, "error": "Arquivo ZIP protegido por senha nao e suportado"}
                pass

        if ext in ("tar", "tar.gz", "tgz", "tar.bz2", "tbz2"):
            rmode = "r:gz" if ext in ("tar.gz", "tgz") else ("r:bz2" if ext in ("tar.bz2", "tbz2") else "r:")
            tf = tarfile.open(arch_full, rmode)
            try:
                members = tf.getmembers()
                if len(members) > MAX_ARCHIVE_FILES:
                    return {"ok": False, "error": "Arquivo TAR excede limite de arquivos"}
                for ti in members:
                    if ti.issym() or ti.islnk() or ti.isdev() or ti.ischr() or ti.isfifo():
                        continue
                    parts = _sanitize_archive_rel(ti.name)
                    if not parts:
                        continue
                    rel_norm = target_norm.rstrip("/") + "/" + "/".join(parts)
                    if _is_rel_denied(rel_norm, deny_set):
                        continue
                    b_parts = [b_str(x) for x in parts]
                    if ti.isdir():
                        out_d = os.path.join(target_real, *b_parts)
                        if not os.path.exists(out_d):
                            os.makedirs(out_d, 0o770)
                            os.chmod(out_d, 0o770)
                            dirs_created += 1
                        _ensure_dir_safe(out_d, target_real)
                    elif ti.isreg():
                        parent_d = target_real if len(b_parts) == 1 else os.path.join(target_real, *b_parts[:-1])
                        if not os.path.exists(parent_d):
                            os.makedirs(parent_d, 0o770)
                            dirs_created += 1
                        parent_real = _ensure_dir_safe(parent_d, target_real)
                        out_f = os.path.join(parent_real, b_parts[-1])
                        if os.path.exists(out_f) and not overwrite:
                            continue
                        total_bytes += int(ti.size)
                        files_extracted += 1
                        if files_extracted > MAX_ARCHIVE_FILES or total_bytes > MAX_ARCHIVE_BYTES:
                            raise ValueError("Limite de seguranca excedido ao extrair")
                        src_f = tf.extractfile(ti)
                        if src_f is not None:
                            with open(out_f, "wb") as dst_f:
                                shutil.copyfileobj(src_f, dst_f, 65536)
                            src_f.close()
                            try:
                                os.chmod(out_f, 0o664)
                            except Exception:
                                pass
                return {
                    "ok": True,
                    "mode": "qnap_native",
                    "dest": target_norm,
                    "extracted_files": files_extracted,
                    "dirs_created": dirs_created,
                    "size": total_bytes
                }
            finally:
                tf.close()

        if ext == "gz":
            out_name = _archive_stem_name(arch_name)
            parts = _sanitize_archive_rel(out_name)
            if not parts or len(parts) != 1:
                return {"ok": False, "error": "Nome de saida invalido"}
            out_f = os.path.join(target_real, b_str(parts[0]))
            if os.path.exists(out_f) and not overwrite:
                return {"ok": False, "error": "O arquivo '%s' ja existe no destino" % parts[0]}
            with gzip.open(arch_full, "rb") as gf, open(out_f, "wb") as df:
                while True:
                    chunk = gf.read(65536)
                    if not chunk:
                        break
                    total_bytes += len(chunk)
                    if total_bytes > MAX_ARCHIVE_BYTES:
                        raise ValueError("Limite de tamanho excedido ao extrair")
                    df.write(chunk)
            try:
                os.chmod(out_f, 0o664)
            except Exception:
                pass
            return {
                "ok": True,
                "mode": "qnap_native",
                "dest": target_norm,
                "extracted_files": 1,
                "dirs_created": 0,
                "size": total_bytes
            }

        # Binarios nativos para .rar, .7z, .tar.xz, .xz ou fallback de zip
        stage_dir = os.path.join(target_real, b_str(".slx_stage_" + uuid.uuid4().hex[:10]))
        os.makedirs(stage_dir, 0o700)
        cmd = None
        if ext == "rar":
            unrar_bin = _find_archive_bin(["unrar", "rar"])
            sevenz_bin = _find_archive_bin(["7z", "7za", "7zz"])
            bsdtar_bin = _find_archive_bin(["bsdtar"])
            if unrar_bin:
                cmd = [unrar_bin, "x", "-o+", "-idq", "-y", "-p-", arch_full, stage_dir + "/"]
            elif sevenz_bin:
                cmd = [sevenz_bin, "x", "-y", "-p-", "-o" + stage_dir, arch_full]
            elif bsdtar_bin:
                cmd = [bsdtar_bin, "-xf", arch_full, "-C", stage_dir]
        elif ext in ("7z", "bz2", "xz", "tar.xz", "txz"):
            sevenz_bin = _find_archive_bin(["7z", "7za", "7zz"])
            tar_bin = _find_archive_bin(["tar", "bsdtar"])
            if ext in ("tar.xz", "txz") and tar_bin:
                cmd = [tar_bin, "-xf", arch_full, "-C", stage_dir]
            elif sevenz_bin:
                cmd = [sevenz_bin, "x", "-y", "-p-", "-o" + stage_dir, arch_full]
        elif ext == "zip":
            unzip_bin = _find_archive_bin(["unzip"])
            sevenz_bin = _find_archive_bin(["7z", "7za", "7zz"])
            if unzip_bin:
                cmd = [unzip_bin, "-q", "-o", "-P", "", arch_full, "-d", stage_dir]
            elif sevenz_bin:
                cmd = [sevenz_bin, "x", "-y", "-p-", "-o" + stage_dir, arch_full]

        if not cmd:
            return {
                "ok": False,
                "needs_gateway_fallback": True,
                "error": "Utilitario para extrair .%s nao encontrado no QNAP" % ext
            }

        rc, out, err = run_cmd(cmd)
        if rc != 0:
            msg = (err or out or "Erro ao extrair arquivo").strip()
            return {"ok": False, "error": "Falha ao extrair (.%s): %s" % (ext, msg[:240])}

        files_moved, dirs_new, bytes_moved = _move_validated_stage(stage_dir, target_real, target_norm, deny_set, overwrite)
        return {
            "ok": True,
            "mode": "qnap_native",
            "dest": target_norm,
            "extracted_files": files_moved,
            "dirs_created": dirs_new,
            "size": bytes_moved
        }
    except Exception as exc:
        return {"ok": False, "error": u_str(str(exc))}
    finally:
        if stage_dir and os.path.exists(stage_dir):
            try:
                shutil.rmtree(stage_dir)
            except Exception:
                pass


def handle_read_text(payload):
    full, _ = safe_join(payload.get("path", ""))
    if not os.path.isfile(full):
        return {"ok": False, "error": "Arquivo nao encontrado"}
    if os.path.getsize(full) > 2 * 1024 * 1024:
        return {"ok": False, "error": "Arquivo muito grande para edicao direta (max 2MB)"}
    with open(full, "rb") as f:
        raw = f.read()
    return {"ok": True, "content": raw.decode("utf-8", "replace")}


def handle_write_text(payload):
    full, _ = safe_join(payload.get("path", ""))
    content = payload.get("content", "")
    with open(full, "wb") as f:
        f.write(b_str(content))
    return {"ok": True}


def handle_search(payload):
    base_full, base_norm = safe_join(payload.get("path", "/"))
    query = u_str(payload.get("query") or "").strip().lower()
    results = []
    if not query or not os.path.isdir(base_full):
        return {"ok": True, "items": []}
    for root, dirs, files in os.walk(base_full):
        dirs[:] = [d for d in dirs if not d.startswith(".") and d not in HIDDEN_SYSTEM_NAMES]
        for name in dirs + files:
            if name.startswith("."):
                continue
            uname = u_str(name)
            if query in uname.lower():
                p = os.path.join(root, name)
                try:
                    st = os.lstat(p)
                    is_dir = os.path.isdir(p)
                    rel = u_str(os.path.relpath(p, BASE_SHARE_DIR)).replace("\\", "/")
                    results.append({
                        "name": uname,
                        "path": u"/" + rel,
                        "is_dir": is_dir,
                        "ext": "" if is_dir else os.path.splitext(uname)[1].lstrip(".").lower(),
                        "size": 0 if is_dir else int(st.st_size),
                        "mtime": int(st.st_mtime),
                        "mode": mode_str(st.st_mode, is_dir)
                    })
                except Exception:
                    pass
                if len(results) >= 150:
                    return {"ok": True, "items": results}
    return {"ok": True, "items": results}


def handle_properties(payload):
    full, norm = safe_join(payload.get("path", "/"))
    if not os.path.exists(full):
        return {"ok": False, "error": "Caminho nao encontrado"}
    total_size = 0
    files_cnt = 0
    dirs_cnt = 0
    if os.path.isfile(full):
        total_size = os.path.getsize(full)
        files_cnt = 1
    else:
        for root, dirs, files in os.walk(full):
            dirs_cnt += len(dirs)
            for fn in files:
                files_cnt += 1
                try:
                    total_size += os.path.getsize(os.path.join(root, fn))
                except Exception:
                    pass
    st = os.lstat(full)
    return {
        "ok": True,
        "properties": {
            "path": norm,
            "size": total_size,
            "size_human": human_size(total_size),
            "files_count": files_cnt,
            "dirs_count": dirs_cnt,
            "mode": mode_str(st.st_mode, os.path.isdir(full)),
            "owner": "admin"
        }
    }


def handle_upload_pull(payload):
    up_id = b_str(payload.get("up_id", ""))
    filename = os.path.basename(b_str(payload.get("filename") or "arquivo.bin").replace("\\", "/"))
    dest_dir, _ = safe_join(payload.get("target_path", "/"))
    if not os.path.isdir(dest_dir):
        return {"ok": False, "error": "Pasta destino inexistente"}
    dest_file = os.path.join(dest_dir, filename)
    url = "%s?route=bridge_get_upload&id=%s" % (API_URL, urlquote(up_id))
    rc, _, err = run_cmd([
        CURL_BIN, "-sk", "--max-time", "55",
        "-H", "X-Bridge-Secret: " + BRIDGE_SECRET,
        url, "-o", dest_file
    ])
    if rc != 0:
        return {"ok": False, "error": "Falha ao baixar upload para QNAP: " + err}
    return {"ok": True, "path": u_str(dest_file)}


EXT_MIME_MAP = {
    "jpg": "image/jpeg",
    "jpeg": "image/jpeg",
    "png": "image/png",
    "gif": "image/gif",
    "webp": "image/webp",
    "bmp": "image/bmp",
    "svg": "image/svg+xml",
    "ico": "image/x-icon",
    "heic": "image/heic",
    "heif": "image/heif",
    "avif": "image/avif",
    "mp3": "audio/mpeg",
    "wav": "audio/wav",
    "ogg": "audio/ogg",
    "oga": "audio/ogg",
    "m4a": "audio/mp4",
    "aac": "audio/aac",
    "flac": "audio/flac",
    "opus": "audio/opus",
    "wma": "audio/x-ms-wma",
    "mp4": "video/mp4",
    "m4v": "video/mp4",
    "webm": "video/webm",
    "mov": "video/quicktime",
    "mkv": "video/x-matroska",
    "avi": "video/x-msvideo",
    "3gp": "video/3gpp",
    "pdf": "application/pdf",
    "txt": "text/plain; charset=utf-8",
    "json": "application/json; charset=utf-8",
    "xml": "application/xml; charset=utf-8"
}


def handle_download_push(payload):
    dl_id = b_str(payload.get("dl_id", ""))
    full, norm = safe_join(payload.get("path", ""))
    if not os.path.exists(full):
        return {"ok": False, "error": "Arquivo ou pasta nao encontrada"}
    deny_set = _normalize_deny_paths(payload.get("deny_paths"))
    if _is_rel_denied(norm, deny_set):
        return {"ok": False, "error": "Acesso negado a este caminho"}
    tmp_zip = None
    send_file = full
    filename = os.path.basename(full)
    if os.path.isdir(full):
        tmp_zip = "/tmp/slx_%s.zip" % dl_id
        with zipfile.ZipFile(tmp_zip, "w", zipfile.ZIP_DEFLATED) as zf:
            for root, dirs, files in os.walk(full):
                rel_dir = os.path.relpath(root, full)
                rel_dir_u = u_str(rel_dir).replace("\\", "/")
                cur_norm = norm if rel_dir_u in (".", "") else (norm.rstrip("/") + "/" + rel_dir_u.strip("/"))
                if _is_rel_denied(cur_norm, deny_set):
                    dirs[:] = []
                    continue
                dirs[:] = [
                    d for d in dirs
                    if not b_str(d).startswith(".")
                    and not _is_rel_denied(cur_norm.rstrip("/") + "/" + u_str(d), deny_set)
                ]
                for fn in files:
                    fp = os.path.join(root, fn)
                    arc = os.path.relpath(fp, os.path.dirname(full))
                    try:
                        zf.write(fp, arc)
                    except Exception:
                        pass
        send_file = tmp_zip
        filename = filename + ".zip"
        mime = "application/zip"
    else:
        ext = os.path.splitext(filename)[1].lstrip(".").lower()
        mime = EXT_MIME_MAP.get(ext) or mimetypes.guess_type(filename)[0] or "application/octet-stream"

    try:
        st = os.stat(send_file)
        fsize = int(st.st_size)
        fmtime = int(st.st_mtime)
    except Exception:
        fsize = 0
        fmtime = int(time.time())

    url = "%s?route=bridge_put_download&id=%s" % (API_URL, urlquote(dl_id))
    rc, _, err = run_cmd([
        CURL_BIN, "-sk", "--max-time", "55", "-X", "POST",
        "-H", "X-Bridge-Secret: " + BRIDGE_SECRET,
        "--data-binary", "@" + send_file,
        url
    ])
    if tmp_zip and os.path.exists(tmp_zip):
        try:
            os.remove(tmp_zip)
        except Exception:
            pass
    if rc != 0:
        return {"ok": False, "error": "Erro ao enviar arquivo para gateway: " + err}
    return {"ok": True, "filename": u_str(filename), "mime": mime, "size": fsize, "mtime": fmtime}


def get_qnap_status():
    st = {"model": "TS-231P", "hostname": "NAS09534B", "firmware": "4.3.6", "ip": "192.168.15.44", "mac": "24:5E:BE:09:53:4B"}
    try:
        rc, out, _ = run_cmd(["/sbin/getcfg", "System", "Version"])
        if rc == 0 and out.strip():
            st["firmware"] = out.strip()
    except Exception:
        pass
    try:
        with open("/proc/loadavg") as f:
            st["cpu_load"] = " ".join(f.read().split()[:3])
    except Exception:
        st["cpu_load"] = "--"
    try:
        with open("/proc/uptime") as f:
            secs = int(float(f.read().split()[0]))
            hrs = secs // 3600
            mins = (secs % 3600) // 60
            st["uptime"] = "%dh %dm" % (hrs, mins)
    except Exception:
        st["uptime"] = "--"
    try:
        mem = {}
        with open("/proc/meminfo") as f:
            for line in f:
                k, v = line.split(":", 1)
                mem[k.strip()] = int(v.strip().split()[0])
        tot = mem.get("MemTotal", 1024000)
        avail = mem.get("MemAvailable", mem.get("MemFree", 0))
        used = tot - avail
        st["memory"] = {
            "total_mb": tot // 1024,
            "used_mb": used // 1024,
            "percent": int(round((used * 100.0) / max(1, tot)))
        }
    except Exception:
        pass
    try:
        sv = os.statvfs(BASE_SHARE_DIR)
        tot = sv.f_blocks * sv.f_frsize
        avail = sv.f_bavail * sv.f_frsize
        used = tot - (sv.f_bfree * sv.f_frsize)
        st["disk"] = {
            "total": tot,
            "used": used,
            "avail": avail,
            "total_human": human_size(tot),
            "used_human": human_size(used),
            "avail_human": human_size(avail),
            "percent": int(round((used * 100.0) / max(1, tot)))
        }
    except Exception:
        pass

    disks = []
    for bay in (1, 2):
        rc, t, _ = run_cmd(["/sbin/get_hd_temp", str(bay)])
        temp = t.strip() if rc == 0 and t.strip().isdigit() else "--"
        disks.append({
            "bay": bay,
            "dev": "/dev/sda" if bay == 1 else "/dev/sdb",
            "model": "WDC WD20EFRX-68EUZN0",
            "size": "1.82 TB",
            "temp": temp
        })
    st["physical_disks"] = disks
    st["raid_summary"] = "/dev/md1 (RAID 1 Espelhamento Ativo)"

    _, ps_out, _ = run_cmd(["ps"])
    st["services"] = {
        "smb": "smbd" in ps_out,
        "ssh": "sshd" in ps_out,
        "web": "thttpd" in ps_out or "_thttpd_" in ps_out
    }
    return st


def _share_everyone_mode(info):
    v_users = info.get("valid_users") or []
    w_list = info.get("write_list") or []
    r_list = info.get("read_list") or []
    inv_list = info.get("invalid_users") or []
    if "@everyone" in inv_list:
        return "none"
    if "@everyone" in v_users:
        if "@everyone" in w_list or ("@everyone" not in r_list and not r_list and not w_list):
            return "rw"
        if "@everyone" in r_list:
            return "ro"
        return "rw" if "@everyone" not in r_list else "ro"
    return "none"


def handle_list_shares():
    smb = parse_smb_shares()
    root_res = list_dir({"path": "/", "show_hidden": False})
    shares = []
    seen = set()
    for it in root_res.get("items", []):
        name = it["name"]
        seen.add(name)
        info = smb.get(name, {})
        shares.append({
            "name": name,
            "nas_path": os.path.join(BASE_SHARE_DIR, name),
            "comment": info.get("comment", ""),
            "size_human": "--",
            "is_smb": (name in smb),
            "public": (info.get("public", "") == "yes"),
            "valid_users": info.get("valid_users", []),
            "write_list": info.get("write_list", []),
            "read_list": info.get("read_list", []),
            "invalid_users": info.get("invalid_users", []),
            "everyone_access": _share_everyone_mode(info)
        })
    for name, info in smb.items():
        if name not in seen and name.lower() not in ("home", "homes"):
            shares.append({
                "name": name,
                "nas_path": info.get("path", os.path.join(BASE_SHARE_DIR, name)),
                "comment": info.get("comment", ""),
                "size_human": "--",
                "is_smb": True,
                "public": (info.get("public", "") == "yes"),
                "valid_users": info.get("valid_users", []),
                "write_list": info.get("write_list", []),
                "read_list": info.get("read_list", []),
                "invalid_users": info.get("invalid_users", []),
                "everyone_access": _share_everyone_mode(info)
            })
    return {"ok": True, "shares": shares}


def handle_create_share(payload):
    name = (payload.get("name") or "").strip()
    comment = (payload.get("comment") or "Pasta ServLynx").strip()
    if not name or not re.match(r"^[a-zA-Z0-9_\-\s]{2,40}$", name):
        return {"ok": False, "error": "Nome de compartilhamento invalido"}
    register_samba_share(name, comment)
    return {"ok": True, "name": name}


def handle_create_private_share(payload):
    name = u_str(payload.get("name") or "").strip()
    nas_user = u_str(payload.get("nas_username") or "").strip()
    comment = u_str(payload.get("comment") or "Pasta Privada ServLynx").strip()
    if not name or not re.match(r"^[a-zA-Z0-9_\-\s]{2,40}$", name):
        return {"ok": False, "error": "Nome invalido. Use apenas letras, numeros, espacos, - ou _ (2 a 40 caracteres)."}
    if not nas_user or not re.match(r"^[a-zA-Z0-9._\-]{2,32}$", nas_user):
        return {"ok": False, "error": "Usuario QNAP invalido para pasta privada."}
    reserved = set([
        "public", "web", "download", "multimedia", "homes", "home",
        "servidor eco", "backup_servidor_eco", "lynx", "musica",
        "recordings", "usb", "printers", "global"
    ])
    if name.lower() in reserved:
        return {"ok": False, "error": "Este nome de pasta e reservado pelo sistema."}

    name_b = b_str(name)
    nas_b = b_str(nas_user)
    comment_b = b_str(comment)
    smb_all = parse_smb_shares()
    for existing_name in smb_all.keys():
        if u_str(existing_name).lower() == name.lower():
            return {"ok": False, "error": "Ja existe uma pasta compartilhada com este nome no QNAP."}

    target_dir = os.path.join(BASE_SHARE_DIR, name_b)
    if os.path.exists(target_dir):
        return {"ok": False, "error": "Ja existe uma pasta com este nome na raiz do QNAP."}

    try:
        os.makedirs(target_dir, 0o700)
        os.chmod(target_dir, 0o700)
    except Exception as exc:
        return {"ok": False, "error": "Falha ao criar pasta privada no QNAP: %s" % exc}

    if pwd is not None:
        try:
            pw = pwd.getpwnam(nas_b)
            os.chown(target_dir, pw.pw_uid, pw.pw_gid)
        except Exception as exc:
            log("Aviso chown pasta privada %s (%s): %s" % (name_b, nas_b, exc))

    if os.path.exists("/usr/bin/setfacl"):
        try:
            run_cmd(["/usr/bin/setfacl", "-b", target_dir])
            run_cmd(["/usr/bin/setfacl", "-m", "u:%s:rwx,d:u:%s:rwx" % (nas_b, nas_b), target_dir])
        except Exception as exc:
            log("Aviso setfacl pasta privada %s (%s): %s" % (name_b, nas_b, exc))

    link_path = os.path.join("/share", name_b)
    if not os.path.exists(link_path):
        try:
            os.symlink(target_dir, link_path)
        except Exception:
            pass

    if os.path.exists("/sbin/setcfg"):
        conf = "/etc/config/smb.conf"
        cmds = [
            ["/sbin/setcfg", name_b, "comment", comment_b, "-f", conf],
            ["/sbin/setcfg", name_b, "path", target_dir, "-f", conf],
            ["/sbin/setcfg", name_b, "browsable", "no", "-f", conf],
            ["/sbin/setcfg", name_b, "public", "no", "-f", conf],
            ["/sbin/setcfg", name_b, "writable", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "hide unreadable", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "oplocks", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "inherit permissions", "yes", "-f", conf],
            ["/sbin/setcfg", name_b, "valid users", '"%s"' % nas_b, "-f", conf],
            ["/sbin/setcfg", name_b, "write list", '"%s"' % nas_b, "-f", conf],
            ["/sbin/setcfg", name_b, "read list", "", "-f", conf],
            ["/sbin/setcfg", name_b, "invalid users", "guest", "-f", conf]
        ]
        for c in cmds:
            run_cmd(c)
        _reload_smb()

    return {"ok": True, "name": name, "path": "/" + name, "nas_username": nas_user}


def handle_delete_share(payload):
    name = (payload.get("name") or "").strip()
    if not name or name in ("Public", "Web", "Download", "Multimedia", "homes"):
        return {"ok": False, "error": "Compartilhamento protegido do sistema QNAP"}
    conf = "/etc/config/smb.conf"
    if os.path.exists("/sbin/rmcfg"):
        run_cmd(["/sbin/rmcfg", name, "-f", conf])
    elif os.path.exists(conf):
        with open(conf, "r") as f:
            lines = f.readlines()
        out = []
        skip = False
        for ln in lines:
            st = ln.strip()
            if st.startswith("[") and st.endswith("]"):
                skip = (st[1:-1].strip() == name)
            if not skip:
                out.append(ln)
        with open(conf, "w") as f:
            f.writelines(out)
    _reload_smb()
    if payload.get("delete_data"):
        target = os.path.join(BASE_SHARE_DIR, name)
        if os.path.isdir(target):
            shutil.rmtree(target)
    return {"ok": True}


def _read_qnap_groups():
    groups = {}
    try:
        with open("/etc/group", "r") as f:
            for line in f:
                parts = line.strip().split(":")
                if len(parts) < 4:
                    continue
                gname = parts[0].strip()
                members = [m.strip() for m in parts[3].split(",") if m.strip()]
                groups[gname] = members
    except Exception:
        pass
    return groups


def _compute_user_share_access(uname, is_admin, share_info):
    if uname == "admin":
        return "rw"
    if not share_info.get("is_smb", True):
        return "none"
    v_users = share_info.get("valid_users") or []
    w_list = share_info.get("write_list") or []
    r_list = share_info.get("read_list") or []
    inv_list = share_info.get("invalid_users") or []

    user_groups = ["everyone"]
    if is_admin:
        user_groups.append("administrators")
    group_tokens = ["@" + g for g in user_groups]

    if uname in inv_list or any(gt in inv_list for gt in group_tokens):
        return "none"

    is_valid = (
        uname in v_users
        or any(gt in v_users for gt in group_tokens)
        or (len(v_users) == 0 and share_info.get("public"))
    )
    if not is_valid:
        return "none"

    if uname in w_list:
        return "rw"
    if uname in r_list:
        return "ro"
    if any(gt in w_list for gt in group_tokens):
        return "rw"
    if any(gt in r_list for gt in group_tokens):
        return "ro"
    # Valid user when share is writable and not restricted to read_list
    if len(r_list) == 0:
        return "rw"
    return "ro"


def handle_list_qnap_users():
    groups = _read_qnap_groups()
    admin_members = set(groups.get("administrators", []))
    shares_res = handle_list_shares()
    shares_list = shares_res.get("shares", [])
    users = []
    try:
        with open("/etc/passwd", "r") as f:
            for line in f:
                parts = line.strip().split(":")
                if len(parts) < 7:
                    continue
                uname, _, uid, gid = parts[0], parts[1], int(parts[2]), int(parts[3])
                gecos = parts[4].strip() if len(parts) > 4 else ""
                if uname == "admin" or (500 <= uid < 65000):
                    is_admin = (uname == "admin" or gid == 0 or uname in admin_members)
                    access_map = {}
                    for sh in shares_list:
                        access_map[sh["name"]] = _compute_user_share_access(uname, is_admin, sh)
                    gecos_items = [x.strip() for x in gecos.split(",") if x.strip() and x.strip() != "Linux User"]
                    users.append({
                        "username": uname,
                        "uid": uid,
                        "group": "administrators" if is_admin else "everyone",
                        "is_admin": is_admin,
                        "comment": gecos_items[0] if gecos_items else "",
                        "share_access": access_map
                    })
    except Exception:
        pass
    return {"ok": True, "users": users}


def handle_create_qnap_user(payload):
    uname = re.sub(r"[^a-zA-Z0-9_]", "", (payload.get("username") or "").strip())[:30]
    pw = payload.get("password") or ""
    is_admin = bool(payload.get("is_admin", False))
    ensure_only = bool(payload.get("ensure_only", False))
    if not uname or uname.lower() in ("root", "guest", "httpdusr") or (uname.lower() == "admin" and not ensure_only):
        return {"ok": False, "error": "Nome de usuario reservado ou invalido para o QNAP"}
    if not ensure_only and len(pw) < 4:
        return {"ok": False, "error": "Usuario ou senha invalida para QNAP (minimo 4 caracteres)"}

    if not os.path.exists("/share/homes"):
        try:
            os.makedirs("/share/homes", 0o755)
        except Exception:
            pass

    home_dir = "/share/homes/" + uname
    grp = "administrators" if is_admin else "everyone"
    # Verifica se usuario ja existe
    rc, _, _ = run_cmd(["id", uname])
    if rc != 0:
        rc_add, out_add, err_add = run_cmd(["/bin/adduser", "-D", "-h", home_dir, "-G", grp, uname])
        if rc_add != 0:
            err_msg = (err_add or out_add or "erro no adduser").strip()
            return {"ok": False, "error": "Falha ao criar usuario no QNAP: " + err_msg}

    if not os.path.exists(home_dir):
        try:
            os.makedirs(home_dir, 0o755)
        except Exception:
            pass

    if uname != "admin":
        _update_qnap_admin_group(uname, is_admin)

    # Define senha Linux e Samba sempre que uma senha valida for enviada
    if len(pw) >= 4:
        pw_input = ("%s\n%s\n" % (pw, pw)).encode("utf-8")
        run_cmd(["passwd", uname], input_data=pw_input)
        smb_bin = "/usr/local/samba/bin/smbpasswd"
        if os.path.exists(smb_bin):
            run_cmd([smb_bin, "-a", "-s", uname], input_data=pw_input)

    return {"ok": True, "username": uname, "existed": (rc == 0), "is_admin": is_admin}


def handle_change_qnap_password(payload):
    uname = re.sub(r"[^a-zA-Z0-9_]", "", (payload.get("username") or "").strip())
    pw = payload.get("password") or ""
    if not uname or len(pw) < 4:
        return {"ok": False, "error": "Dados invalidos"}
    pw_input = ("%s\n%s\n" % (pw, pw)).encode("utf-8")
    run_cmd(["passwd", uname], input_data=pw_input)
    smb_bin = "/usr/local/samba/bin/smbpasswd"
    if os.path.exists(smb_bin):
        run_cmd([smb_bin, "-a", "-s", uname], input_data=pw_input)
    return {"ok": True}


def handle_delete_qnap_user(payload):
    uname = re.sub(r"[^a-zA-Z0-9_]", "", (payload.get("username") or "").strip())
    if not uname or uname in ("admin", "guest", "httpdusr"):
        return {"ok": False, "error": "Nao e possivel remover este usuario do sistema"}
    smb_bin = "/usr/local/samba/bin/smbpasswd"
    if os.path.exists(smb_bin):
        run_cmd([smb_bin, "-x", uname])
    run_cmd(["/bin/deluser", uname])
    _update_qnap_admin_group(uname, False)

    # Limpa eventuais entradas do usuario nas ACLs Samba e enfileira limpeza POSIX em segundo plano
    smb_all = parse_smb_shares()
    cleaned_acl = False
    cleanup_dirs = []
    for sh_b, info in smb_all.items():
        v_users = list(info.get("valid_users") or [])
        w_list = list(info.get("write_list") or [])
        r_list = list(info.get("read_list") or [])
        inv_list = list(info.get("invalid_users") or [])
        if uname in v_users or uname in w_list or uname in r_list or uname in inv_list:
            v_users, w_list, r_list, inv_list = _apply_token_mode(
                v_users, w_list, r_list, inv_list, uname, "none", protect_via_invalid=False
            )
            _save_smb_share_acl(sh_b, v_users, w_list, r_list, inv_list, reload_smb=False, sync_users=[], skip_posix_acl=True)
            cleaned_acl = True
        sh_dir = os.path.join(BASE_SHARE_DIR, sh_b)
        if os.path.isdir(sh_dir) and os.path.exists("/usr/bin/setfacl"):
            cleanup_dirs.append(sh_dir)
    if cleaned_acl:
        _reload_smb()
    if cleanup_dirs:
        _enqueue_acl_job(_cleanup_deleted_user_acls, (uname, cleanup_dirs), "cleanup_user=%s" % uname)
    return {"ok": True}


def handle_qnap_action(payload):
    act = payload.get("action", "")
    if act == "beep":
        run_cmd(["/sbin/hal_app", "--se_buzzer", "enc_id=0,mode=1"])
        return {"ok": True}
    if act == "restart_smb":
        run_cmd(["/etc/init.d/smb.sh", "restart"])
        return {"ok": True}
    return {"ok": False, "error": "Acao desconhecida"}


def _format_smb_tokens(tokens):
    out = []
    seen = set()
    for t in tokens:
        s = b_str(t).strip()
        if not s or s in seen:
            continue
        seen.add(s)
        if s.startswith("@"):
            g = s[1:].strip('"\' ')
            out.append('@"%s"' % g)
        else:
            u = s.strip('"\' ')
            out.append('"%s"' % u)
    return ",".join(out)


def _ensure_token(lst, tok):
    if tok not in lst:
        lst.append(tok)


def _remove_token(lst, tok):
    return [x for x in lst if x != tok]


_ACL_QUEUE = queue_mod.Queue()
_ACL_WORKER_LOCK = threading.Lock()
_ACL_WORKER_STARTED = False


def _acl_worker_loop():
    while True:
        fn, args, label = _ACL_QUEUE.get()
        try:
            log("[ACL-BG] Iniciando: %s" % label)
            fn(*args)
            log("[ACL-BG] Concluido: %s" % label)
        except Exception as exc:
            log("[ACL-BG] Erro em %s: %s" % (label, exc))
        finally:
            _ACL_QUEUE.task_done()


def _enqueue_acl_job(fn, args, label):
    global _ACL_WORKER_STARTED
    with _ACL_WORKER_LOCK:
        if not _ACL_WORKER_STARTED:
            t = threading.Thread(target=_acl_worker_loop)
            t.daemon = True
            t.start()
            _ACL_WORKER_STARTED = True
    _ACL_QUEUE.put((fn, args, label))


def _dir_has_user_acl(target_dir, uname):
    if not os.path.isdir(target_dir) or not os.path.exists("/usr/bin/getfacl"):
        return True
    try:
        rc_g, out_g, _ = run_cmd(["/usr/bin/getfacl", target_dir])
        if rc_g != 0:
            return True
        return ("user:%s:" % uname) in out_g
    except Exception:
        return True


def _cleanup_deleted_user_acls(uname, share_dirs):
    for sh_dir in share_dirs:
        if not _dir_has_user_acl(sh_dir, uname):
            continue
        try:
            run_cmd(["/usr/bin/setfacl", "-R", "-x", "u:%s,d:u:%s" % (uname, uname), sh_dir])
        except Exception as exc:
            log("[ACL-BG] setfacl -x falhou em %s para %s: %s" % (sh_dir, uname, exc))


def _reload_smb():
    """Recarrega smb.conf no QTS sem derrubar conexoes SMB ativas."""
    smbctl = "/usr/local/samba/bin/smbcontrol"
    if os.path.exists(smbctl):
        rc, _, _ = run_cmd([smbctl, "smbd", "reload-config"])
        if rc == 0:
            return True
    rc, _, _ = run_cmd(["/usr/bin/killall", "-HUP", "smbd"])
    return rc == 0


def _save_smb_share_acl(share_name, valid_users, write_list, read_list, invalid_users, comment=None, reload_smb=True, sync_users=None, async_acl=True, skip_posix_acl=False):
    name_b = b_str(share_name).strip()
    if not name_b or not os.path.exists("/sbin/setcfg"):
        return False, "setcfg indisponivel ou pasta invalida"

    conf = "/etc/config/smb.conf"
    smb_all = parse_smb_shares()
    target_dir = os.path.join(BASE_SHARE_DIR, name_b)
    if name_b not in smb_all:
        if not os.path.exists(target_dir):
            os.makedirs(target_dir, 0o770)
        register_samba_share(name_b, b_str(comment) if comment is not None else "Pasta ServLynx")

    # Garante sempre acesso administrativo ao root e admin
    _ensure_token(valid_users, "root")
    _ensure_token(valid_users, "admin")
    _ensure_token(write_list, "admin")
    read_list = _remove_token(read_list, "admin")
    read_list = _remove_token(read_list, "root")
    invalid_users = _remove_token(invalid_users, "admin")
    invalid_users = _remove_token(invalid_users, "root")

    cmds = [
        ["/sbin/setcfg", name_b, "writable", "yes", "-f", conf],
        ["/sbin/setcfg", name_b, "public", "no", "-f", conf],
        ["/sbin/setcfg", name_b, "hide unreadable", "yes", "-f", conf],
        ["/sbin/setcfg", name_b, "valid users", _format_smb_tokens(valid_users), "-f", conf],
        ["/sbin/setcfg", name_b, "write list", _format_smb_tokens(write_list), "-f", conf],
        ["/sbin/setcfg", name_b, "read list", _format_smb_tokens(read_list), "-f", conf],
        ["/sbin/setcfg", name_b, "invalid users", _format_smb_tokens(invalid_users), "-f", conf]
    ]
    if comment is not None:
        cmds.append(["/sbin/setcfg", name_b, "comment", b_str(comment).strip(), "-f", conf])

    for c in cmds:
        run_cmd(c)
    if not skip_posix_acl:
        if async_acl:
            _enqueue_acl_job(
                _sync_share_posix_acl,
                (target_dir, list(write_list), list(read_list), list(sync_users) if sync_users is not None else None),
                "share=%s" % name_b
            )
        else:
            _sync_share_posix_acl(target_dir, write_list, read_list, only_users=sync_users)
    if reload_smb:
        _reload_smb()
    return True, None


def _sync_share_posix_acl(target_dir, write_list, read_list, only_users=None):
    """Alinha as ACLs POSIX da pasta com as permissoes SMB do compartilhamento.

    O Samba do QNAP (vfs acl_xattr) usa estas ACLs para montar a ACL do Windows.
    Sem elas, pastas criadas pelo agente (rodando como admin) ficam acessiveis
    apenas ao admin via SMB, mesmo com o usuario em 'valid users'.
    Quando only_users e informado, altera apenas os usuarios listados para nao
    sobrescrever ACLs personalizadas de subpastas de outros usuarios.
    """
    if not os.path.isdir(target_dir) or not os.path.exists("/usr/bin/setfacl"):
        return
    filter_set = None
    if only_users is not None:
        filter_set = set(b_str(x).strip().strip('"').lower() for x in only_users if x)
        if not filter_set:
            return
    skip = {"root", "admin", "guest", "everyone"}
    specs = []
    for tok in write_list:
        u = b_str(tok).strip().strip('"')
        if u and not u.startswith("@") and u.lower() not in skip:
            if filter_set is None or u.lower() in filter_set:
                specs.append("u:%s:rwx" % u)
                specs.append("d:u:%s:rwx" % u)
    write_names = set(b_str(t).strip().strip('"') for t in write_list)
    for tok in read_list:
        u = b_str(tok).strip().strip('"')
        if u and u not in write_names and not u.startswith("@") and u.lower() not in skip:
            if filter_set is None or u.lower() in filter_set:
                specs.append("u:%s:r-x" % u)
                specs.append("d:u:%s:r-x" % u)
    if not specs:
        return
    try:
        run_cmd(["/usr/bin/setfacl", "-R", "-m", ",".join(specs), target_dir])
    except Exception as exc:
        log("setfacl falhou em %s: %s" % (target_dir, exc))


def _sync_user_path_acls(uname, share_root_modes, path_access):
    """Sincroniza ACLs POSIX granulares (rw/ro/none/traverse) de pastas e subpastas."""
    if not uname or uname.lower() in ("root", "admin", "guest", "everyone"):
        return False
    if not os.path.exists("/usr/bin/setfacl"):
        return False

    grouped = {}
    if isinstance(path_access, dict):
        for raw_p, raw_m in path_access.items():
            mode = str(raw_m or "").strip().lower()
            if mode not in ("rw", "ro", "none"):
                continue
            parts = [p for p in u_str(raw_p).replace("\\", "/").split("/") if p and p != "."]
            if len(parts) < 2:
                continue
            sh = b_str(parts[0])
            rel_norm = "/" + "/".join(parts)
            grouped.setdefault(sh, []).append((rel_norm, mode))

    all_shares = set()
    if isinstance(share_root_modes, dict):
        for k in share_root_modes.keys():
            all_shares.add(b_str(k).strip())
    for k in grouped.keys():
        all_shares.add(k)

    perm_map = {"rw": "rwx", "ro": "r-x", "none": "---"}
    changed = False
    for sh in sorted(all_shares):
        if not sh or "/" in sh or ".." in sh:
            continue
        sh_dir = os.path.join(BASE_SHARE_DIR, sh)
        if not os.path.isdir(sh_dir):
            continue
        rmode = str((share_root_modes or {}).get(u_str(sh), (share_root_modes or {}).get(sh, ""))).strip().lower()
        rules = grouped.get(sh, [])
        rules.sort(key=lambda pair: (pair[0].count("/"), len(pair[0])))
        has_allowed_sub = any(m in ("rw", "ro") for _, m in rules)

        if rmode == "none" and not has_allowed_sub:
            if not _dir_has_user_acl(sh_dir, uname):
                continue
            try:
                run_cmd(["/usr/bin/setfacl", "-R", "-x", "u:%s,d:u:%s" % (uname, uname), sh_dir])
                changed = True
            except Exception as exc:
                log("setfacl -x falhou em %s para %s: %s" % (sh_dir, uname, exc))
            continue

        if rmode == "rw":
            base_perm = "rwx"
        elif rmode == "ro":
            base_perm = "r-x"
        elif rmode in ("traverse", "none"):
            base_perm = "---"
        else:
            base_perm = None

        if base_perm is not None:
            try:
                run_cmd(["/usr/bin/setfacl", "-R", "-m", "u:%s:%s,d:u:%s:%s" % (uname, base_perm, uname, base_perm), sh_dir])
                changed = True
            except Exception as exc:
                log("setfacl base falhou em %s para %s: %s" % (sh_dir, uname, exc))

        rule_map = {}
        for rel_norm, mode in rules:
            rule_map[rel_norm] = mode
            try:
                full_target, _ = safe_join(rel_norm)
            except Exception:
                continue
            if not os.path.exists(full_target):
                continue
            p = perm_map[mode]
            try:
                if os.path.isdir(full_target):
                    run_cmd(["/usr/bin/setfacl", "-R", "-m", "u:%s:%s,d:u:%s:%s" % (uname, p, uname, p), full_target])
                else:
                    run_cmd(["/usr/bin/setfacl", "-m", "u:%s:%s" % (uname, p), full_target])
                changed = True
            except Exception as exc:
                log("setfacl subpasta falhou em %s para %s: %s" % (full_target, uname, exc))

        # Garante listagem somente-leitura (r-x) nao recursiva nos ancestrais bloqueados
        # quando ha subpasta liberada (mantem default:--- e oculta irmas via hide unreadable = yes)
        share_root_norm = "/" + u_str(sh)
        traversed = set()
        for rel_norm, mode in rules:
            if mode not in ("rw", "ro"):
                continue
            segs = [s for s in rel_norm.split("/") if s]
            for i in range(1, len(segs)):
                anc_norm = "/" + "/".join(segs[:i])
                if anc_norm in traversed:
                    continue
                if anc_norm == share_root_norm:
                    anc_mode = rmode if rmode else ""
                else:
                    anc_mode = ""
                    best_len = -1
                    for rp, rm in rule_map.items():
                        if anc_norm == rp or anc_norm.startswith(rp + "/"):
                            if len(rp) > best_len:
                                best_len = len(rp)
                                anc_mode = rm
                    if anc_mode == "":
                        anc_mode = rmode
                if anc_mode in ("traverse", "none"):
                    try:
                        anc_dir, _ = safe_join(anc_norm)
                        if os.path.isdir(anc_dir):
                            run_cmd(["/usr/bin/setfacl", "-m", "u:%s:r-x" % uname, anc_dir])
                            traversed.add(anc_norm)
                            changed = True
                    except Exception as exc:
                        log("setfacl traverse falhou em %s para %s: %s" % (anc_norm, uname, exc))
    return changed


def _apply_token_mode(valid_users, write_list, read_list, invalid_users, token, mode, protect_via_invalid=False):
    valid_users = _remove_token(valid_users, token)
    write_list = _remove_token(write_list, token)
    read_list = _remove_token(read_list, token)
    invalid_users = _remove_token(invalid_users, token)
    if mode == "rw":
        _ensure_token(valid_users, token)
        _ensure_token(write_list, token)
    elif mode == "ro":
        _ensure_token(valid_users, token)
        _ensure_token(read_list, token)
    elif mode == "none" and protect_via_invalid:
        _ensure_token(invalid_users, token)
    return valid_users, write_list, read_list, invalid_users


def _update_qnap_admin_group(uname, is_admin):
    if not uname or uname == "admin" or is_admin is None:
        return
    try:
        with open("/etc/group", "r") as f:
            lines = f.readlines()
        new_lines = []
        changed = False
        for line in lines:
            if line.startswith("administrators:"):
                parts = line.rstrip("\n").split(":")
                if len(parts) >= 4:
                    members = [m.strip() for m in parts[3].split(",") if m.strip()]
                    if is_admin:
                        if uname not in members:
                            members.append(uname)
                            changed = True
                    else:
                        if uname in members and uname != "admin":
                            members = [m for m in members if m != uname]
                            changed = True
                    if "admin" not in members:
                        members.insert(0, "admin")
                    new_lines.append("%s:%s:%s:%s\n" % (parts[0], parts[1], parts[2], ",".join(members)))
                    continue
            new_lines.append(line)
        if changed:
            with open("/etc/group", "w") as f:
                f.writelines(new_lines)
    except Exception:
        pass


def handle_set_qnap_user_access(payload):
    uname = re.sub(r"[^a-zA-Z0-9_]", "", (payload.get("username") or "").strip())
    if not uname:
        return {"ok": False, "error": "Usuario QNAP invalido"}
    rc, _, _ = run_cmd(["id", uname])
    if rc != 0:
        return {"ok": False, "error": "Usuario QNAP nao encontrado: " + uname}

    if payload.get("is_admin") is not None and uname != "admin":
        _update_qnap_admin_group(uname, bool(payload.get("is_admin")))

    share_access = payload.get("share_access") or {}
    if not isinstance(share_access, dict):
        return {"ok": False, "error": "Formato share_access invalido"}

    smb_all = parse_smb_shares()
    groups = _read_qnap_groups()
    user_is_admin = (uname == "admin" or uname in groups.get("administrators", []))

    has_granular = (not user_is_admin) and (payload.get("path_access") is not None or payload.get("share_root_modes") is not None)
    updated_count = 0
    for sh_name, raw_mode in share_access.items():
        sh_b = b_str(sh_name).strip()
        if not sh_b:
            continue
        # Impede travamento do usuario admin
        mode = "rw" if uname == "admin" else (str(raw_mode or "none").lower())
        if mode not in ("rw", "ro", "none"):
            mode = "none"

        info = smb_all.get(sh_b, {})
        v_users = list(info.get("valid_users") or [])
        w_list = list(info.get("write_list") or [])
        r_list = list(info.get("read_list") or [])
        inv_list = list(info.get("invalid_users") or [])

        has_group_grant = ("@everyone" in v_users) or (user_is_admin and "@administrators" in v_users)
        v_users, w_list, r_list, inv_list = _apply_token_mode(
            v_users, w_list, r_list, inv_list, uname, mode, protect_via_invalid=has_group_grant
        )
        ok, err = _save_smb_share_acl(
            sh_b, v_users, w_list, r_list, inv_list,
            reload_smb=False, sync_users=[uname], async_acl=True, skip_posix_acl=has_granular
        )
        if not ok:
            return {"ok": False, "error": err or "Falha ao atualizar ACL"}
        updated_count += 1

    if has_granular:
        _enqueue_acl_job(
            _sync_user_path_acls,
            (uname, dict(payload.get("share_root_modes") or {}), dict(payload.get("path_access") or {})),
            "user=%s" % uname
        )

    if updated_count > 0:
        _reload_smb()
    return {"ok": True, "username": uname, "updated_shares": updated_count, "path_acls_queued": has_granular}


def handle_set_share_access(payload):
    sh_name = b_str(payload.get("name") or "").strip()
    if not sh_name or "/" in sh_name or ".." in sh_name:
        return {"ok": False, "error": "Nome de pasta compartilhada invalido"}

    smb_all = parse_smb_shares()
    info = smb_all.get(sh_name, {})
    v_users = list(info.get("valid_users") or [])
    w_list = list(info.get("write_list") or [])
    r_list = list(info.get("read_list") or [])
    inv_list = list(info.get("invalid_users") or [])

    ev_access = payload.get("everyone_access")
    ev_changed = False
    if ev_access in ("rw", "ro", "none"):
        v_users, w_list, r_list, inv_list = _apply_token_mode(
            v_users, w_list, r_list, inv_list, "@everyone", ev_access, protect_via_invalid=False
        )
        ev_changed = True

    qnap_access = payload.get("qnap_access") or {}
    groups = _read_qnap_groups()
    admin_members = set(groups.get("administrators", []))
    changed_users = []

    if isinstance(qnap_access, dict):
        for raw_u, raw_mode in qnap_access.items():
            uname = re.sub(r"[^a-zA-Z0-9_]", "", str(raw_u).strip())
            if not uname or uname in ("root", "admin"):
                continue
            mode = str(raw_mode or "none").lower()
            if mode not in ("rw", "ro", "none"):
                mode = "none"
            has_group_grant = ("@everyone" in v_users) or (uname in admin_members and "@administrators" in v_users)
            v_users, w_list, r_list, inv_list = _apply_token_mode(
                v_users, w_list, r_list, inv_list, uname, mode, protect_via_invalid=has_group_grant
            )
            changed_users.append(uname)

    comment = payload.get("comment")
    sync_target = None if ev_changed else changed_users
    ok, err = _save_smb_share_acl(sh_name, v_users, w_list, r_list, inv_list, comment=comment, reload_smb=True, sync_users=sync_target)
    if not ok:
        return {"ok": False, "error": err or "Falha ao atualizar permissao da pasta"}
    return {
        "ok": True,
        "name": sh_name,
        "valid_users": v_users,
        "write_list": w_list,
        "read_list": r_list,
        "invalid_users": inv_list
    }


def _syncthing_api(method, path, payload=None, timeout=15):
    """Chama a REST API local (127.0.0.1:8384) do Syncthing no QNAP."""
    api_key = _load_local_secret("SYNCTHING_API_KEY")
    if not api_key:
        return None, "SYNCTHING_API_KEY nao configurada no QNAP"
    url = "http://127.0.0.1:8384" + path
    headers = {"X-API-Key": api_key}
    data = None
    if payload is not None:
        data = json.dumps(payload).encode("utf-8")
        headers["Content-Type"] = "application/json"
    req = url_req.Request(url, data=data, headers=headers)
    req.get_method = lambda: method
    try:
        resp = url_req.urlopen(req, timeout=timeout)
        raw = resp.read().decode("utf-8", "replace").strip()
        if not raw:
            return {}, None
        return json.loads(raw), None
    except Exception as exc:
        return None, str(exc)


def _valid_syncthing_id(dev_id):
    s = str(dev_id or "").strip().upper()
    if re.match(r"^[A-Z0-9]{7}(-[A-Z0-9]{7}){7}$", s):
        return s
    compact = s.replace("-", "").replace(" ", "")
    if re.match(r"^[A-Z0-9]{56}$", compact):
        return "-".join([compact[i:i+7] for i in range(0, 56, 7)])
    return ""


def handle_syncthing_status():
    st, err = _syncthing_api("GET", "/rest/system/status", timeout=8)
    if err or not isinstance(st, dict):
        return {"ok": True, "online": False, "error": err or "Syncthing offline"}
    ver, _ = _syncthing_api("GET", "/rest/system/version", timeout=6)
    cfg, _ = _syncthing_api("GET", "/rest/config", timeout=8)
    folders_cnt = len(cfg.get("folders", [])) if isinstance(cfg, dict) else 0
    devices_cnt = len(cfg.get("devices", [])) if isinstance(cfg, dict) else 0
    return {
        "ok": True,
        "online": True,
        "device_id": st.get("myID", ""),
        "version": ver.get("version", "") if isinstance(ver, dict) else "",
        "folders_count": folders_cnt,
        "devices_count": max(0, devices_cnt - 1)
    }


def handle_syncthing_pair_device(payload):
    dev_id = _valid_syncthing_id(payload.get("device_id"))
    if not dev_id:
        return {"ok": False, "error": "ID do dispositivo Syncthing invalido (esperado formato XXXXXXX-XXXXXXX-...)."}
    dev_name = u_str(payload.get("device_name") or "Dispositivo ServLynx").strip()[:64] or "Dispositivo ServLynx"
    raw_folders = payload.get("folders") or []
    if not isinstance(raw_folders, list) or len(raw_folders) == 0:
        return {"ok": False, "error": "Selecione pelo menos uma pasta para sincronizar."}

    st, err = _syncthing_api("GET", "/rest/system/status", timeout=8)
    if err or not isinstance(st, dict):
        return {"ok": False, "error": "Syncthing offline no QNAP: %s" % (err or "")}
    my_id = st.get("myID", "")

    cfg, err_cfg = _syncthing_api("GET", "/rest/config", timeout=12)
    if err_cfg or not isinstance(cfg, dict):
        return {"ok": False, "error": "Falha ao ler configuracao do Syncthing: %s" % (err_cfg or "")}

    devices = cfg.setdefault("devices", [])
    existing_dev = None
    for d in devices:
        if str(d.get("deviceID", "")).upper() == dev_id:
            existing_dev = d
            break
    if existing_dev is None:
        devices.append({
            "deviceID": dev_id,
            "name": dev_name,
            "addresses": ["dynamic"],
            "compression": "metadata",
            "introducer": False,
            "autoAcceptFolders": False
        })
    else:
        existing_dev["name"] = dev_name
        existing_dev["autoAcceptFolders"] = False

    folders = cfg.setdefault("folders", [])
    paired_out = []
    ignore_lines = "\n".join(["~$*", "Thumbs.db", "desktop.ini", ".DS_Store", "_Historico_Sync", ""])

    for f_req in raw_folders:
        rel_in = f_req.get("path") if isinstance(f_req, dict) else f_req
        mode = str(f_req.get("mode", "rw") if isinstance(f_req, dict) else "rw").lower()
        if mode not in ("rw", "ro"):
            mode = "ro"
        try:
            full_dir, rel_norm = safe_join(rel_in)
        except Exception as exc:
            return {"ok": False, "error": "Caminho invalido: %s" % exc}
        if rel_norm == "/" or not os.path.isdir(full_dir):
            return {"ok": False, "error": "Pasta nao encontrada no QNAP: %s" % rel_norm}

        # Cria .stignore apenas se ainda nao existir
        stignore = os.path.join(full_dir, ".stignore")
        if not os.path.exists(stignore):
            try:
                with open(stignore, "wb") as igf:
                    igf.write(ignore_lines.encode("utf-8"))
            except Exception:
                pass
        stfolder = os.path.join(full_dir, ".stfolder")
        if not os.path.exists(stfolder):
            try:
                os.makedirs(stfolder, 0o755)
            except Exception:
                pass

        tag = "rw" if mode == "rw" else "ro"
        h = hashlib.sha1(b_str(rel_norm)).hexdigest()[:12]
        fid = "slx_%s_%s" % (tag, h)
        base_lbl = os.path.basename(rel_norm.rstrip("/")) or "Pasta"
        flabel = base_lbl if mode == "rw" else (base_lbl + " (Somente Leitura)")
        ftype = "sendreceive" if mode == "rw" else "sendonly"

        existing_fl = None
        for fl in folders:
            if fl.get("id") == fid:
                existing_fl = fl
                break
        if existing_fl is None:
            existing_fl = {
                "id": fid,
                "label": flabel,
                "path": full_dir,
                "type": ftype,
                "rescanIntervalS": 3600,
                "fsWatcherEnabled": True,
                "fsWatcherDelayS": 10,
                "ignorePerms": True,
                "autoNormalize": True,
                "versioning": {
                    "type": "trashcan",
                    "params": {"cleanoutDays": "30"}
                },
                "devices": [{"deviceID": my_id}]
            }
            folders.append(existing_fl)
        else:
            existing_fl["path"] = full_dir
            existing_fl["type"] = ftype
            existing_fl["ignorePerms"] = True
            existing_fl["fsWatcherEnabled"] = True

        fl_devs = existing_fl.setdefault("devices", [])
        if not any(str(x.get("deviceID", "")).upper() == my_id.upper() for x in fl_devs):
            fl_devs.append({"deviceID": my_id})
        if not any(str(x.get("deviceID", "")).upper() == dev_id for x in fl_devs):
            fl_devs.append({"deviceID": dev_id})

        paired_out.append({
            "id": fid,
            "label": flabel,
            "path": u_str(rel_norm),
            "mode": mode,
            "type": ftype
        })

    _, put_err = _syncthing_api("PUT", "/rest/config", payload=cfg, timeout=18)
    if put_err:
        return {"ok": False, "error": "Falha ao gravar configuracao no Syncthing: %s" % put_err}
    return {
        "ok": True,
        "qnap_device_id": my_id,
        "device_id": dev_id,
        "device_name": dev_name,
        "folders": paired_out
    }


def handle_syncthing_unpair_device(payload):
    dev_id = _valid_syncthing_id(payload.get("device_id"))
    if not dev_id:
        return {"ok": False, "error": "ID do dispositivo Syncthing invalido."}
    remove_device = bool(payload.get("remove_device", True))
    folder_ids = set(payload.get("folder_ids") or [])

    cfg, err_cfg = _syncthing_api("GET", "/rest/config", timeout=12)
    if err_cfg or not isinstance(cfg, dict):
        return {"ok": False, "error": "Falha ao ler configuracao do Syncthing: %s" % (err_cfg or "")}

    for fl in cfg.get("folders", []):
        if folder_ids and fl.get("id") not in folder_ids:
            continue
        fl["devices"] = [d for d in fl.get("devices", []) if str(d.get("deviceID", "")).upper() != dev_id]

    if remove_device:
        cfg["devices"] = [d for d in cfg.get("devices", []) if str(d.get("deviceID", "")).upper() != dev_id]

    _, put_err = _syncthing_api("PUT", "/rest/config", payload=cfg, timeout=15)
    if put_err:
        return {"ok": False, "error": "Falha ao atualizar configuracao do Syncthing: %s" % put_err}
    return {"ok": True, "device_id": dev_id}


def _dispatch_task_inner(task):
    action = task.get("action")
    payload = task.get("payload") or {}
    try:
        if action == "list_dir":
            return list_dir(payload)
        if action == "mkdir":
            return handle_mkdir(payload)
        if action == "touch":
            return handle_touch(payload)
        if action == "rename":
            return handle_rename(payload)
        if action in ("copy", "move"):
            return handle_copy_or_move(action, payload)
        if action == "delete":
            return handle_delete(payload)
        if action == "read_text":
            return handle_read_text(payload)
        if action == "write_text":
            return handle_write_text(payload)
        if action == "search":
            return handle_search(payload)
        if action == "properties":
            return handle_properties(payload)
        if action == "compress_archive":
            return handle_compress_archive(payload)
        if action == "extract_archive":
            return handle_extract_archive(payload)
        if action == "upload_pull":
            return handle_upload_pull(payload)
        if action == "download_push":
            return handle_download_push(payload)
        if action == "qnap_status":
            return {"ok": True, "status": get_qnap_status()}
        if action == "list_shares":
            return handle_list_shares()
        if action == "create_share":
            return handle_create_share(payload)
        if action == "create_private_share":
            return handle_create_private_share(payload)
        if action == "delete_share":
            return handle_delete_share(payload)
        if action == "set_share_access":
            return handle_set_share_access(payload)
        if action == "list_qnap_users":
            return handle_list_qnap_users()
        if action == "create_qnap_user":
            return handle_create_qnap_user(payload)
        if action == "change_qnap_password":
            return handle_change_qnap_password(payload)
        if action == "delete_qnap_user":
            return handle_delete_qnap_user(payload)
        if action == "set_qnap_user_access":
            return handle_set_qnap_user_access(payload)
        if action == "qnap_action":
            return handle_qnap_action(payload)
        if action == "syncthing_status":
            return handle_syncthing_status()
        if action == "syncthing_pair_device":
            return handle_syncthing_pair_device(payload)
        if action == "syncthing_unpair_device":
            return handle_syncthing_unpair_device(payload)
        return {"ok": False, "error": "Acao nao suportada: " + str(action)}
    except Exception as exc:
        return {"ok": False, "error": str(exc)}


def dispatch_task(task):
    action = task.get("action")
    if action in _ADMIN_MUTATE_ACTIONS:
        with _ADMIN_MUTEX:
            return _dispatch_task_inner(task)
    return _dispatch_task_inner(task)


def _worker_loop(q, name):
    while True:
        task = q.get()
        try:
            tid = task.get("id")
            log("[%s] Executando tarefa [%s]: %s" % (name, tid, task.get("action")))
            result = dispatch_task(task)
            curl_json("bridge_reply", {"id": tid, "result": result}, timeout=20)
        except Exception as exc:
            log("[%s] Erro no worker: %s" % (name, str(exc)))
        finally:
            q.task_done()


def _start_worker_pool():
    fast_q = queue_mod.Queue(maxsize=64)
    io_q = queue_mod.Queue(maxsize=64)
    for i in range(1, 4):
        t = threading.Thread(target=_worker_loop, args=(fast_q, "fast-%d" % i))
        t.daemon = True
        t.start()
    for i in range(1, 3):
        t = threading.Thread(target=_worker_loop, args=(io_q, "io-%d" % i))
        t.daemon = True
        t.start()
    return fast_q, io_q


def _push_state_async():
    if not _STATE_PUSH_LOCK.acquire(False):
        return

    def _run():
        try:
            push_initial_state()
        finally:
            _STATE_PUSH_LOCK.release()

    t = threading.Thread(target=_run)
    t.daemon = True
    t.start()


def push_initial_state():
    try:
        root_res = list_dir({"path": "/", "show_hidden": False})
        shares_res = handle_list_shares()
        st = get_qnap_status()
        curl_json("bridge_push_state", {
            "agent": AGENT_ID,
            "qnap_status": st,
            "root_items": root_res.get("items", []),
            "shares": shares_res.get("shares", [])
        }, timeout=15)
        log("Estado inicial do QNAP sincronizado com servlynx.lynxems.com.br")
    except Exception as exc:
        log("Aviso ao sincronizar estado inicial: " + str(exc))


_LOCK_FP = None


def acquire_single_instance_lock():
    """Ensure only one qnap_bridge daemon runs at a time using kernel flock."""
    global _LOCK_FP
    lock_path = "/tmp/servlynx_qnap_bridge.lock"
    pid_path = "/share/CACHEDEV1_DATA/.servlynx/bridge.pid"
    _LOCK_FP = open(lock_path, "a+")
    try:
        fcntl.flock(_LOCK_FP.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except IOError:
        sys.exit(0)
    _LOCK_FP.seek(0)
    _LOCK_FP.truncate()
    _LOCK_FP.write(str(os.getpid()) + "\n")
    _LOCK_FP.flush()
    try:
        with open(pid_path, "w") as pf:
            pf.write(str(os.getpid()) + "\n")
    except Exception:
        pass


def daemonize(log_file):
    if os.fork() > 0:
        sys.exit(0)
    os.setsid()
    if os.fork() > 0:
        sys.exit(0)
    sys.stdout.flush()
    sys.stderr.flush()
    try:
        if os.path.exists(log_file) and os.path.getsize(log_file) > 2 * 1024 * 1024:
            old_log = log_file + ".old"
            if os.path.exists(old_log):
                os.remove(old_log)
            os.rename(log_file, old_log)
    except Exception:
        pass
    si = open("/dev/null", "r")
    so = open(log_file, "a+", 0)
    os.dup2(si.fileno(), sys.stdin.fileno())
    os.dup2(so.fileno(), sys.stdout.fileno())
    os.dup2(so.fileno(), sys.stderr.fileno())


def main():
    if "--daemon" in sys.argv:
        daemonize("/share/CACHEDEV1_DATA/.servlynx/bridge.log")
    acquire_single_instance_lock()
    log("Iniciando ServLynx QNAP Native Bridge Agent (PID %d)..." % os.getpid())
    fast_q, io_q = _start_worker_pool()
    log("Pool 2 pistas ativo: 3 fast + 2 io")
    _push_state_async()
    last_state_push = time.time()

    while True:
        try:
            if io_q.qsize() >= 6:
                time.sleep(0.25)
                continue
            res = curl_json("bridge_poll", query="wait=11&agent=" + AGENT_ID, timeout=18)
            for task in res.get("tasks", []):
                action = task.get("action")
                target_q = io_q if action in _HEAVY_ACTIONS else fast_q
                try:
                    target_q.put(task, timeout=2)
                except queue_mod.Full:
                    log("Fila cheia para tarefa [%s]: %s" % (task.get("id"), action))
                    curl_json("bridge_reply", {
                        "id": task.get("id"),
                        "result": {"ok": False, "error": "Servidor ocupado no momento. Tente novamente em instantes."}
                    }, timeout=10)

            if time.time() - last_state_push > 45:
                _push_state_async()
                last_state_push = time.time()
        except Exception as exc:
            log("Erro no loop bridge: " + str(exc))
            time.sleep(3)


if __name__ == "__main__":
    main()
