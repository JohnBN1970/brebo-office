#!/usr/bin/python3
"""Root-owned bootstrap ONLY. Never execute deploy-writable PHP with root rights.

Explicitly scoped to the existing functional Office-test collector. Root only
checks trusted config and grants descriptor-pinned read ACLs. The same importer
and DB transaction then run permanently as the PHP-FPM user.
"""
import errno
import os
import pwd
import re
import stat
import struct
import subprocess
import sys
from pathlib import Path

POOL = Path("/etc/php/8.3/fpm/pool.d/brebo-office-test.conf")
IMPORT = "/srv/brebo/office-test/current/bin/office-maildir-import.php"
COLLECTOR = "beheer@testmail.brebobv.nl"
USER = "brebo-deploy"
REQUIRED = ("OFFICE_INTAKE_PDO_DSN", "OFFICE_INTAKE_DB_USER",
            "OFFICE_INTAKE_DB_PASSWORD", "OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT")
OPTIONAL = ("OFFICE_MAIL_BOARD_SCHEMA_VERIFIED", "OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED",
            "OFFICE_TEST_CRM_ENABLED", "OFFICE_CRM_AUTH_MODE", "OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED",
            "OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED")
DIR_FLAGS = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
FILE_FLAGS = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK

class Blocked(Exception):
    pass

def literal(raw):
    raw = raw.strip()
    if raw.startswith(('"', "'")):
        if len(raw) < 2 or raw[-1] != raw[0] or raw[0] in raw[1:-1]:
            raise Blocked("POOL_VALUE_AMBIGUOUS")
        raw = raw[1:-1]
    if not raw or any(c in raw for c in ("\x00", "\r", "\n", "\\", "$", '"', "'")):
        raise Blocked("POOL_VALUE_AMBIGUOUS")
    return raw

def pool_environment(text):
    section = None
    values = {}
    props = {}
    wanted = set(REQUIRED + OPTIONAL + ("OFFICE_BASE_PATH", "OFFICE_TEST_MAIL_DELIVERY_ENABLED"))
    for line in text.splitlines():
        if line.strip().startswith(("#", ";")):
            continue
        match = re.fullmatch(r"\s*\[([^\]]+)\]\s*", line)
        if match:
            section = match[1]
            continue
        if section != "brebo-office-test":
            continue
        match = re.fullmatch(r"\s*(user|group)\s*=\s*(.+)", line)
        if match:
            if match[1] in props:
                raise Blocked("POOL_DUPLICATE_IDENTITY")
            props[match[1]] = literal(match[2])
        match = re.fullmatch(r"\s*env\[([A-Z0-9_]+)\]\s*=\s*(.+)", line)
        if match and match[1] in wanted:
            if match[1] in values:
                raise Blocked("POOL_DUPLICATE_SETTING")
            values[match[1]] = literal(match[2])
    if props != {"user": USER, "group": "brebo"}:
        raise Blocked("POOL_IDENTITY_MISMATCH")
    if any(not values.get(key) for key in REQUIRED):
        raise Blocked("POOL_IMPORT_SETTINGS_MISSING")
    if values.get("OFFICE_BASE_PATH", "/office-test") != "/office-test":
        raise Blocked("POOL_NOT_TEST")
    if values.get("OFFICE_TEST_MAIL_DELIVERY_ENABLED", "enabled") != "enabled":
        raise Blocked("MAIL_DELIVERY_DISABLED")
    dsn = values["OFFICE_INTAKE_PDO_DSN"]
    if not dsn.startswith("mysql:") or re.findall(r"(?:^|;)dbname=([^;]+)", dsn[6:]) != ["brebo_office_test"]:
        raise Blocked("DATABASE_SCOPE_INVALID")
    root = values["OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT"]
    if not re.fullmatch(r"/[A-Za-z0-9_./-]+", root) or root in ("/", "/var", "/srv", "/tmp"):
        raise Blocked("STORAGE_PATH_INVALID")
    env = {key: values[key] for key in REQUIRED + OPTIONAL if key in values}
    env.update(OFFICE_BASE_PATH="/office-test", OFFICE_TEST_MAIL_DELIVERY_ENABLED="enabled",
               OFFICE_MAIL_IMPORT_COLLECTOR=COLLECTOR, PATH="/usr/bin:/bin", LANG="C.UTF-8")
    return env

def private_root_config():
    fd = os.open(POOL, FILE_FLAGS)
    with os.fdopen(fd, "r", encoding="utf-8") as stream:
        s = os.fstat(stream.fileno())
        if not stat.S_ISREG(s.st_mode) or s.st_uid != 0 or s.st_nlink != 1 or s.st_mode & 0o077:
            raise Blocked("POOL_UNSAFE")
        if s.st_size > 262144:
            raise Blocked("POOL_TOO_LARGE")
        return pool_environment(stream.read())

def acl_entries(fd):
    try:
        data = os.getxattr(fd, "system.posix_acl_access")
    except OSError as exc:
        if exc.errno == errno.ENODATA:
            return []
        raise Blocked("ACL_UNAVAILABLE") from None
    if len(data) < 4 or (len(data)-4) % 8 or struct.unpack_from("<I",data)[0] != 2:
        raise Blocked("ACL_FORMAT_INVALID")
    return list(struct.iter_unpack("<HHI", data[4:]))

def needs_acl(mode, entries, uid, permission):
    """Refuse unexpected existing grants rather than changing their effective mask."""
    if not entries:
        if mode & 0o077:
            raise Blocked("EXISTING_ACL_NOT_PRIVATE")
        return True
    allowed = {1, 2, 4, 16, 32}
    if any(tag not in allowed or perm > 7 or (tag == 2 and identity != uid)
           or (tag in (4,32) and perm != 0) for tag,perm,identity in entries):
        raise Blocked("EXISTING_ACL_NOT_PRIVATE")
    users=[perm for tag,perm,identity in entries if tag==2 and identity==uid]
    masks=[perm for tag,perm,identity in entries if tag==16]
    if len(users)>1 or len(masks)!=1:
        raise Blocked("ACL_FORMAT_INVALID")
    # Replace even an over-broad grant; never grant write to Maildir.
    return users != [permission] or masks != [permission]

def grant(fd, uid, permission, *, empty_lock=False, apply=True):
    entries=acl_entries(fd)
    mode=os.fstat(fd).st_mode
    if empty_lock and not entries:
        # Legacy root-owned empty lock was 0644. Keep owner and inode.
        if apply:
            os.fchmod(fd, 0o600)
        mode=0o600
    needed=needs_acl(mode,entries,uid,permission)
    if not apply or not needed:
        return
    mask="".join(ch if permission & bit else "-" for ch,bit in zip("rwx",(4,2,1)))
    subprocess.run(["/usr/bin/setfacl","-m",f"u:{uid}:{mask},m::{mask}","--",f"/proc/self/fd/{fd}"],
                   pass_fds=(fd,),stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,
                   check=True,timeout=10)
    if needs_acl(os.fstat(fd).st_mode,acl_entries(fd),uid,permission):
        raise Blocked("ACL_VERIFY_FAILED")

def open_dir(parent, name, owner):
    fd=os.open(name,DIR_FLAGS,dir_fd=parent)
    s=os.fstat(fd)
    if s.st_uid!=owner:
        os.close(fd)
        raise Blocked("MAILDIR_OWNER_INVALID")
    return fd

def prepare_maildir(uid, *, apply=True):
    vmail=pwd.getpwnam("vmail").pw_uid
    descriptors=[]
    try:
        root=open_dir(None,"/var/vmail",vmail);descriptors.append(root)
        domain=open_dir(root,"testmail.brebobv.nl",vmail);descriptors.append(domain)
        box=open_dir(domain,"beheer",vmail);descriptors.append(box)
        # Ancestors permit traversal only; no enumeration of other mailboxes.
        for fd in (root,domain,box):
            grant(fd,uid,1,apply=apply)
        for folder in ("new","cur"):
            sub=open_dir(box,folder,vmail);descriptors.append(sub)
            grant(sub,uid,5,apply=apply)
            for name in os.listdir(sub):
                try:
                    fd=os.open(name,FILE_FLAGS,dir_fd=sub)
                except OSError as exc:
                    if exc.errno in (errno.ENOENT,errno.ELOOP):
                        continue
                    raise
                try:
                    s=os.fstat(fd)
                    if not stat.S_ISREG(s.st_mode):
                        continue
                    if s.st_uid!=vmail or s.st_nlink!=1:
                        raise Blocked("MAIL_FILE_OWNER_INVALID")
                    grant(fd,uid,4,apply=apply)
                finally:
                    os.close(fd)
    finally:
        for fd in reversed(descriptors):
            os.close(fd)
    lock="/tmp/brebo-office-maildir-import.lock"
    if not apply:
        try:
            fd=os.open(lock,FILE_FLAGS)
        except FileNotFoundError:
            return
    else:
        try:
            fd=os.open(lock,os.O_RDWR|os.O_NOFOLLOW|os.O_CREAT|os.O_EXCL,0o600)
        except FileExistsError:
            fd=os.open(lock,os.O_RDWR|os.O_NOFOLLOW|os.O_NONBLOCK)
    try:
        s=os.fstat(fd)
        if not stat.S_ISREG(s.st_mode) or s.st_uid!=0 or s.st_nlink!=1 or s.st_size!=0:
            raise Blocked("IMPORT_LOCK_UNSAFE")
        grant(fd,uid,6,empty_lock=True,apply=apply)
    finally:
        os.close(fd)

def main():
    if os.geteuid()!=0 or sys.argv[1:] not in (["--check"],["--run"]):
        raise Blocked("ROOT_OPERATOR_REQUIRED")
    installed=Path(__file__)
    s=installed.lstat()
    if installed.resolve()!=installed or not stat.S_ISREG(s.st_mode) or s.st_uid!=0 or s.st_mode & 0o077:
        raise Blocked("INSTALL_ROOT_OWNED_COPY_FIRST")
    user=pwd.getpwnam(USER)
    if not user.pw_uid or not user.pw_gid:
        raise Blocked("SERVICE_IDENTITY_INVALID")
    env=private_root_config()
    root=env["OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT"]
    active_release=os.path.realpath("/srv/brebo/office-test/current")
    if os.path.realpath(root)!=root or not os.path.isdir(root):
        raise Blocked("STORAGE_OWNER_INVALID")
    storage=os.stat(root)
    if storage.st_uid!=user.pw_uid or storage.st_mode & 0o077:
        raise Blocked("STORAGE_OWNER_INVALID")
    if any(root==path or root.startswith(path+"/") for path in
           (active_release,"/srv/brebo/office-test/releases","/var/www")):
        raise Blocked("STORAGE_INSIDE_RELEASE")
    # Scope and DB preflight always execute with unprivileged credentials.
    result=subprocess.run(["/usr/bin/php",IMPORT,"--verify-collector"],env=env,cwd="/",
                          user=user.pw_uid,group=user.pw_gid,extra_groups=[],
                          capture_output=True,text=True,timeout=30)
    if result.returncode or result.stdout.strip()!="MAIL_IMPORT_PREFLIGHT=OK":
        raise Blocked("COLLECTOR_PREFLIGHT_BLOCKED")
    if sys.argv[1]=="--check":
        prepare_maildir(user.pw_uid,apply=False)
        print("MAIL_IMPORT_RUNTIME_PREFLIGHT=OK")
        return
    prepare_maildir(user.pw_uid)
    os.umask(0o077)
    os.chdir("/")
    os.setgroups([])
    os.setgid(user.pw_gid)
    os.setuid(user.pw_uid)
    if os.geteuid()!=user.pw_uid or os.getuid()!=user.pw_uid:
        raise Blocked("PRIVILEGE_DROP_FAILED")
    print("MAIL_IMPORT_RUN_AS=brebo-deploy",flush=True)
    os.execve("/usr/bin/php",["/usr/bin/php",IMPORT],env)

if __name__=="__main__":
    try:
        main()
    except Blocked as exc:
        print("MAIL_IMPORT_RUNTIME_ERROR="+str(exc),file=sys.stderr)
        sys.exit(2)
    except (OSError,ValueError,KeyError,subprocess.SubprocessError):
        print("MAIL_IMPORT_RUNTIME_ERROR=SYSTEM_PREFLIGHT_FAILED",file=sys.stderr)
        sys.exit(2)
