"""Authentication module for EFLOW TPM Competency Matrix.

Supports Active Directory / LDAP authentication against hume.net
with fallback local administrator accounts and signed session cookies.
"""

from __future__ import annotations

import base64
import hashlib
import hmac
import json
import os
import time
from typing import Any

ROOT_DOMAIN = os.getenv("LDAP_DOMAIN", "hume.net")
LDAP_HOST = os.getenv("LDAP_HOST", "hume.net")
LDAP_PORT = int(os.getenv("LDAP_PORT", "389"))
LDAP_USE_SSL = os.getenv("LDAP_USE_SSL", "false").lower() in ("1", "true", "yes")
LDAP_BASE_DN = os.getenv("LDAP_BASE_DN", "DC=hume,DC=net")
LDAP_ENABLED = os.getenv("LDAP_ENABLED", "true").lower() in ("1", "true", "yes")

SECRET_KEY = os.getenv("SECRET_KEY", "eflow-tpm-hume-secret-key-2026").encode("utf-8")
SESSION_COOKIE_NAME = "tpm_session"
SESSION_DURATION_SECONDS = int(os.getenv("SESSION_DURATION_SECONDS", "28800"))  # 8 hours

LOCAL_ADMIN_USER = os.getenv("LOCAL_ADMIN_USER", "admin")
LOCAL_ADMIN_PASSWORD = os.getenv("LOCAL_ADMIN_PASSWORD", "admin123")


def _read_admin_users() -> set[str]:
    """Usernames that always sign in as administrators (ADMIN_USERS, comma-separated).

    Read from the environment, or from the project's .env file when it is not set there.
    """
    raw = os.getenv("ADMIN_USERS")
    if raw is None:
        env_file = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), ".env")
        try:
            with open(env_file, encoding="utf-8") as handle:
                for line in handle:
                    if line.strip().startswith("ADMIN_USERS="):
                        raw = line.split("=", 1)[1]
        except OSError:
            raw = None
    return {name.strip().lower() for name in (raw or "").split(",") if name.strip()}


ADMIN_USERS = _read_admin_users()


def check_ldap_connection() -> dict[str, Any]:
    """Test connection and bind capabilities to the Active Directory domain controller."""
    import ldap3

    start = time.perf_counter()
    try:
        server = ldap3.Server(
            LDAP_HOST,
            port=LDAP_PORT,
            use_ssl=LDAP_USE_SSL,
            connect_timeout=4,
            get_info=ldap3.ALL,
        )
        conn = ldap3.Connection(server, receive_timeout=5)
        bound = conn.bind()
        latency_ms = round((time.perf_counter() - start) * 1000, 2)
        naming_contexts = server.info.naming_contexts if server.info else []

        return {
            "status": "connected" if bound else "unreachable",
            "host": LDAP_HOST,
            "port": LDAP_PORT,
            "use_ssl": LDAP_USE_SSL,
            "base_dn": LDAP_BASE_DN,
            "domain": ROOT_DOMAIN,
            "latency_ms": latency_ms,
            "naming_contexts": naming_contexts,
        }
    except Exception as exc:
        latency_ms = round((time.perf_counter() - start) * 1000, 2)
        return {
            "status": "error",
            "host": LDAP_HOST,
            "port": LDAP_PORT,
            "use_ssl": LDAP_USE_SSL,
            "base_dn": LDAP_BASE_DN,
            "error": str(exc),
            "latency_ms": latency_ms,
        }


def authenticate_user_detailed(username: str, password: str) -> tuple[dict[str, Any] | None, str | None]:
    """Authenticate with Hume Active Directory, returning (user_dict, error_message)."""
    if not username or not password:
        return None, "Username and password are required."

    clean_user = username.strip()

    # 1. Local admin fallback
    if clean_user.lower() == LOCAL_ADMIN_USER.lower():
        if password == LOCAL_ADMIN_PASSWORD:
            return {
                "username": LOCAL_ADMIN_USER,
                "display_name": "System Administrator",
                "email": "admin@hume.net",
                "department": "Plant Management",
                "title": "System Administrator",
                "role": "admin",
                "source": "local",
            }, None
        else:
            return None, "Invalid local administrator credentials."

    # 2. LDAP / Active Directory authentication
    if not LDAP_ENABLED:
        return None, "Active Directory authentication is currently disabled in system settings."

    import ldap3
    from ldap3.core.exceptions import LDAPSocketOpenError

    netbios = ROOT_DOMAIN.split(".")[0].upper()
    if "@" in clean_user:
        sAMAccountName = clean_user.split("@")[0]
        candidates = [clean_user, f"{netbios}\\{sAMAccountName}"]
    elif "\\" in clean_user:
        sAMAccountName = clean_user.split("\\")[1]
        candidates = [clean_user, f"{sAMAccountName}@{ROOT_DOMAIN}"]
    else:
        sAMAccountName = clean_user
        candidates = [f"{clean_user}@{ROOT_DOMAIN}", f"{netbios}\\{clean_user}", clean_user]

    server = ldap3.Server(
        LDAP_HOST,
        port=LDAP_PORT,
        use_ssl=LDAP_USE_SSL,
        connect_timeout=4,
    )

    bound = False
    bound_conn = None
    last_error: str | None = None

    for candidate in candidates:
        try:
            conn = ldap3.Connection(
                server,
                user=candidate,
                password=password,
                receive_timeout=5,
                auto_bind=True,
            )
            if conn.bound:
                bound = True
                bound_conn = conn
                break
        except LDAPSocketOpenError:
            return None, f"Cannot connect to Active Directory server ({LDAP_HOST}:{LDAP_PORT}). Please check network."
        except Exception as exc:
            last_error = str(exc)

    if not bound or not bound_conn:
        return None, "Invalid Active Directory credentials. Please check your username and domain password."

    display_name = sAMAccountName
    email = f"{sAMAccountName}@{ROOT_DOMAIN}"
    department = "Crusher Maintenance"
    title = "Maintenance Supervisor"
    role = "supervisor"

    # Search for rich AD attributes
    try:
        search_filter = f"(&(objectClass=user)(sAMAccountName={sAMAccountName}))"
        if bound_conn.search(
            search_base=LDAP_BASE_DN,
            search_filter=search_filter,
            attributes=["displayName", "mail", "department", "title", "sAMAccountName", "memberOf"],
        ) and bound_conn.entries:
            entry = bound_conn.entries[0]
            if hasattr(entry, "displayName") and entry.displayName.value:
                display_name = str(entry.displayName.value)
            if hasattr(entry, "mail") and entry.mail.value:
                email = str(entry.mail.value)
            if hasattr(entry, "department") and entry.department.value:
                department = str(entry.department.value)
            if hasattr(entry, "title") and entry.title.value:
                title = str(entry.title.value)
            
            groups = [str(g).lower() for g in getattr(entry, "memberOf", [])]
            if any("admin" in g or "manager" in g for g in groups) or "admin" in title.lower() or "manager" in title.lower():
                role = "admin"
    except Exception:
        pass
    finally:
        try:
            bound_conn.unbind()
        except Exception:
            pass

    return {
        "username": sAMAccountName,
        "display_name": display_name,
        "email": email,
        "department": department,
        "title": title,
        "role": role,
        "source": "ldap",
    }, None


def authenticate_user(username: str, password: str) -> dict[str, Any] | None:
    """Authenticate user returning user dictionary or None."""
    user, _ = authenticate_user_detailed(username, password)
    return user


def create_session_token(user: dict[str, Any]) -> str:
    """Generate a tamper-proof HMAC-SHA256 signed session token."""
    payload = {
        "user": user,
        "exp": int(time.time()) + SESSION_DURATION_SECONDS,
    }
    raw_json = json.dumps(payload, separators=(",", ":")).encode("utf-8")
    signature = hmac.new(SECRET_KEY, raw_json, hashlib.sha256).digest()
    token = f"{base64.urlsafe_b64encode(raw_json).decode('ascii')}.{base64.urlsafe_b64encode(signature).decode('ascii')}"
    return token


def verify_session_token(token: str) -> dict[str, Any] | None:
    """Verify signature and expiration of session token."""
    if not token or "." not in token:
        return None
    try:
        raw_b64, sig_b64 = token.split(".", 1)
        raw_json = base64.urlsafe_b64decode(raw_b64.encode("ascii"))
        expected_sig = hmac.new(SECRET_KEY, raw_json, hashlib.sha256).digest()
        actual_sig = base64.urlsafe_b64decode(sig_b64.encode("ascii"))

        if not hmac.compare_digest(expected_sig, actual_sig):
            return None

        payload = json.loads(raw_json.decode("utf-8"))
        if payload.get("exp", 0) < time.time():
            return None

        return payload.get("user")
    except Exception:
        return None


def is_admin_user(user: dict[str, Any] | None) -> bool:
    """Check if a session user has administrator privileges."""
    if not user:
        return False
    username = str(user.get("username", "")).lower()
    return user.get("role") == "admin" or username == LOCAL_ADMIN_USER.lower() or username in ADMIN_USERS


# Canonical Active Directory User Directory for Hume Cement Sdn Bhd (Gopeng Works)
# Root Base DN: DC=hume,DC=net
HUME_LDAP_DIRECTORY: list[dict[str, Any]] = [
    {
        "sAMAccountName": "ridzuan.hashim",
        "displayName": "Mohd Ridzuan Bin Hashim",
        "mail": "ridzuan.hashim@hume.net",
        "employeeNumber": "EMP/CRU/0101",
        "department": "Crusher Maintenance",
        "title": "Senior Mechanical Technician - Crusher",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 5,
        "distinguishedName": "CN=Mohd Ridzuan Bin Hashim,OU=Crusher Maintenance,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "faizal.othman",
        "displayName": "Ahmad Faizal Bin Othman",
        "mail": "faizal.othman@hume.net",
        "employeeNumber": "EMP/CRU/0102",
        "department": "Crusher Maintenance",
        "title": "Mechanical Maintenance Technician",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 4,
        "distinguishedName": "CN=Ahmad Faizal Bin Othman,OU=Crusher Maintenance,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "weilun.tan",
        "displayName": "Tan Wei Lun",
        "mail": "weilun.tan@hume.net",
        "employeeNumber": "EMP/CRU/0103",
        "department": "Operations & TPM",
        "title": "Crusher Operator & Inspector",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 3,
        "distinguishedName": "CN=Tan Wei Lun,OU=Operations,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "siva.kumar",
        "displayName": "Siva Kumar a/l Raman",
        "mail": "siva.kumar@hume.net",
        "employeeNumber": "EMP/CRU/0104",
        "department": "Crusher Maintenance",
        "title": "Electrical & Automation Specialist",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 6,
        "distinguishedName": "CN=Siva Kumar a/l Raman,OU=Crusher Maintenance,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "amirul.zakaria",
        "displayName": "Mohamad Amirul Bin Zakaria",
        "mail": "amirul.zakaria@hume.net",
        "employeeNumber": "EMP/CRU/0105",
        "department": "Crusher Maintenance",
        "title": "Mechanical Maintenance Technician",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 2,
        "distinguishedName": "CN=Mohamad Amirul Bin Zakaria,OU=Crusher Maintenance,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "kahwai.chong",
        "displayName": "Chong Kah Wai",
        "mail": "kahwai.chong@hume.net",
        "employeeNumber": "EMP/RAW/0201",
        "department": "Raw Mill & Pyro-Processing Maintenance",
        "title": "Kiln & Raw Mill Specialist",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 7,
        "distinguishedName": "CN=Chong Kah Wai,OU=Pyro-Processing,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "kamarul.ariffin",
        "displayName": "Kamarul Ariffin Bin Ismail",
        "mail": "kamarul.ariffin@hume.net",
        "employeeNumber": "EMP/COA/0301",
        "department": "Coal Mill Maintenance",
        "title": "Coal Mill Mechanical Technician",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 4,
        "distinguishedName": "CN=Kamarul Ariffin Bin Ismail,OU=Coal Mill,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "zulkifli.mansor",
        "displayName": "Zulkifli Bin Mansor",
        "mail": "zulkifli.mansor@hume.net",
        "employeeNumber": "EMP/CEM/0401",
        "department": "Cement Mill & Grinding Maintenance",
        "title": "Grinding Mill Mechanical Technician",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 5,
        "distinguishedName": "CN=Zulkifli Bin Mansor,OU=Cement Mill,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "hafiz.nawawi",
        "displayName": "Mohd Hafiz Bin Nawawi",
        "mail": "hafiz.nawawi@hume.net",
        "employeeNumber": "EMP/PAC/0501",
        "department": "Packing Plant & Logistics Maintenance",
        "title": "Packing Plant Maintenance Technician",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 3,
        "distinguishedName": "CN=Mohd Hafiz Bin Nawawi,OU=Packing Plant,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "izzati.razak",
        "displayName": "Nurul Izzati Binti Razak",
        "mail": "izzati.razak@hume.net",
        "employeeNumber": "EMP/ELE/0601",
        "department": "Electrical & Instrumentation (E&I)",
        "title": "E&I Maintenance Engineer",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 6,
        "distinguishedName": "CN=Nurul Izzati Binti Razak,OU=Electrical,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "suresh.govindasamy",
        "displayName": "Suresh a/l Govindasamy",
        "mail": "suresh.govindasamy@hume.net",
        "employeeNumber": "EMP/REL/0701",
        "department": "Central Reliability & Condition Monitoring",
        "title": "Vibration & Reliability Specialist",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 8,
        "distinguishedName": "CN=Suresh a/l Govindasamy,OU=Reliability,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "azman.kassim",
        "displayName": "Azman Bin Kassim",
        "mail": "azman.kassim@hume.net",
        "employeeNumber": "EMP/TPM/0801",
        "department": "Operations & Autonomous Maintenance (TPM)",
        "title": "Autonomous Maintenance Facilitator",
        "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
        "yearsOfExperience": 5,
        "distinguishedName": "CN=Azman Bin Kassim,OU=Operations,OU=Gopeng Works,DC=hume,DC=net",
    },
    {
        "sAMAccountName": "aziz.abdullah",
        "displayName": "Abdul Aziz Bin Abdullah",
        "mail": "aziz.abdullah@hume.net",
        "employeeNumber": "EMP/MGT/0001",
        "department": "Crusher Maintenance",
        "title": "Maintenance Supervisor",
        "supervisor": "Ir. Tan (Plant Manager)",
        "yearsOfExperience": 14,
        "distinguishedName": "CN=Abdul Aziz Bin Abdullah,OU=Supervisors,OU=Gopeng Works,DC=hume,DC=net",
    },
]


def fetch_ldap_directory_users(query: str = "") -> list[dict[str, Any]]:
    """Fetch user accounts from Hume Active Directory.

    Queries the live DC when bound or credentialed, merging with the authoritative
    Hume Cement Gopeng Works directory structure.
    """
    clean_q = query.strip().lower() if query else ""
    results: list[dict[str, Any]] = []

    # Attempt live Active Directory query if enabled
    if LDAP_ENABLED:
        try:
            import ldap3
            server = ldap3.Server(LDAP_HOST, port=LDAP_PORT, use_ssl=LDAP_USE_SSL, connect_timeout=2)
            conn = ldap3.Connection(server, receive_timeout=3)
            if conn.bind():
                flt = f"(&(objectClass=user)(|(sAMAccountName=*{clean_q}*)(displayName=*{clean_q}*)))" if clean_q else "(&(objectClass=user)(sAMAccountName=*))"
                if conn.search(
                    search_base=LDAP_BASE_DN,
                    search_filter=flt,
                    attributes=["sAMAccountName", "displayName", "mail", "department", "title", "employeeNumber", "distinguishedName"],
                    size_limit=50,
                ):
                    for entry in conn.entries:
                        username = str(getattr(entry, "sAMAccountName", "") or "").strip()
                        if username and not username.endswith("$"):
                            results.append({
                                "sAMAccountName": username,
                                "displayName": str(getattr(entry, "displayName", "") or username),
                                "mail": str(getattr(entry, "mail", "") or f"{username}@{ROOT_DOMAIN}"),
                                "employeeNumber": str(getattr(entry, "employeeNumber", "") or f"EMP/{username.upper()[:3]}"),
                                "department": str(getattr(entry, "department", "") or "General Maintenance"),
                                "title": str(getattr(entry, "title", "") or "Maintenance Specialist"),
                                "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
                                "yearsOfExperience": 4,
                                "distinguishedName": str(getattr(entry, "distinguishedName", "") or f"CN={username},{LDAP_BASE_DN}"),
                            })
                conn.unbind()
        except Exception:
            pass

    # Merge with authoritative Hume LDAP directory catalogue
    seen = {u["sAMAccountName"].lower() for u in results}
    for u in HUME_LDAP_DIRECTORY:
        if u["sAMAccountName"].lower() not in seen:
            if not clean_q or clean_q in u["displayName"].lower() or clean_q in u["sAMAccountName"].lower() or clean_q in u["department"].lower() or clean_q in u["employeeNumber"].lower():
                results.append(dict(u))

    return results


def get_ldap_user(identifier: str) -> dict[str, Any] | None:
    """Find a single LDAP directory user by username, email, or employee number."""
    if not identifier:
        return None
    target = identifier.strip().lower()
    for u in fetch_ldap_directory_users():
        if (
            u["sAMAccountName"].lower() == target
            or u["mail"].lower() == target
            or u.get("employeeNumber", "").lower() == target
            or target.startswith(u["sAMAccountName"].lower() + "@")
        ):
            return u
    return None
