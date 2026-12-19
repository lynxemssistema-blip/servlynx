#!/usr/bin/env python3
"""Deploy ServLynx QNAP Native Bridge Agent (qnap_bridge.py + secrets.json) to QNAP via SSH."""

import sys
from server import sync_qnap_agent_files, qnap, QNAP_HOST


def main():
    print(f"Conectando ao QNAP ({QNAP_HOST}) para atualizar qnap_bridge.py...")
    try:
        changed = sync_qnap_agent_files(restart_if_changed=True)
        out_ps, _ = qnap.exec("ps | grep '[q]nap_bridge.py'")
        out_tools, _ = qnap.exec(
            "for b in unrar rar 7z 7za 7zz unzip zip tar bsdtar; do "
            "p=$(which $b 2>/dev/null || find /usr/local /opt /bin /usr/bin /sbin -maxdepth 3 -name $b 2>/dev/null | head -n 1); "
            "[ -n \"$p\" ] && echo \"$b=$p\"; done"
        )
        print("Sincronizado!" if changed else "Agente ja estava na versao mais recente.")
        print("Processo ativo no QNAP:\n" + (out_ps.strip() or "(nao encontrado)"))
        print("Ferramentas de compactacao detectadas no QNAP:\n" + (out_tools.strip() or "(apenas Python zipfile/tarfile)"))
    except Exception as exc:
        print(f"Erro ao conectar/atualizar QNAP ({QNAP_HOST}): {exc}", file=sys.stderr)
        sys.exit(1)


if __name__ == "__main__":
    main()
