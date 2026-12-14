#!/usr/bin/python3
"""Root-owned collector bootstrap; scoped storage helper runs only unprivileged.
Never execute deploy-writable PHP or Python with root rights.

Explicitly scoped to the existing functional Office-test collector. Root only
checks trusted config and grants descriptor-pinned read ACLs. The same importer
and DB transaction then run permanently as the existing deploy/import user.
The split HTTP identity only has the existing named private storage ACL.
"""
import errno
import grp
import hashlib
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
POOL_USER = "brebo-office-test"
SHARED_ROOT = "/srv/brebo/private/office-test-mail"
SHARED_MODE = "OFFICE_MAIL_IMPORT_SHARED_STORAGE"
ACL_UNDEFINED_ID = 0xffffffff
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
    # The current VPS intentionally separates the HTTP and import identities.
    # Retain the former single-user layout only for its private 0700 storage.
    if props not in ({"user": USER, "group": "brebo"}, {"user": POOL_USER, "group": "brebo"}):
        raise Blocked("POOL_IDENTITY_MISMATCH")
    shared = props["user"] == POOL_USER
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
    if shared and root != SHARED_ROOT:
        raise Blocked("SHARED_STORAGE_ROOT_MISMATCH")
    env = {key: values[key] for key in REQUIRED + OPTIONAL if key in values}
    # Derived from the exact trusted pool identity, never copied from pool flags.
    if shared:
        env[SHARED_MODE] = "enabled"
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

def acl_entries(fd, attribute="system.posix_acl_access"):
    try:
        data = os.getxattr(fd, attribute)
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

def shared_identities():
    writer = pwd.getpwnam(USER)
    reader = pwd.getpwnam(POOL_USER)
    group = grp.getgrnam("brebo").gr_gid
    if not writer.pw_uid or not reader.pw_uid or not group or writer.pw_uid == reader.pw_uid or writer.pw_gid != group:
        raise Blocked("SHARED_STORAGE_IDENTITY_INVALID")
    return writer.pw_uid, reader.pw_uid, group

def expected_shared_acl(reader, owner=7, permission=7):
    return [(1,owner,ACL_UNDEFINED_ID),(2,permission,reader),(4,0,ACL_UNDEFINED_ID),
            (16,permission,ACL_UNDEFINED_ID),(32,0,ACL_UNDEFINED_ID)]

def assert_shared_root(fd, writer, reader, group):
    s=os.fstat(fd)
    expected=sorted(expected_shared_acl(reader))
    if (not stat.S_ISDIR(s.st_mode) or s.st_uid!=writer or s.st_gid!=group
            or stat.S_IMODE(s.st_mode)!=0o2770
            or sorted(acl_entries(fd))!=expected
            or sorted(acl_entries(fd,"system.posix_acl_default"))!=expected):
        raise Blocked("SHARED_STORAGE_ROOT_ACL_MISMATCH")

def open_shared_root(writer, reader, group):
    if os.path.realpath(SHARED_ROOT)!=SHARED_ROOT:
        raise Blocked("SHARED_STORAGE_ROOT_MISMATCH")
    fd=os.open(SHARED_ROOT,DIR_FLAGS)
    try:
        assert_shared_root(fd,writer,reader,group)
        return fd
    except BaseException:
        os.close(fd)
        raise

def shared_original_access(fd, writer, reader, group, directory):
    """Inspect one descriptor. Accept only private owner or the named FPM ACL.
    In particular, never expand a mask over dormant group/other grants."""
    s=os.fstat(fd)
    owner=7 if directory else 6
    if (not (stat.S_ISDIR(s.st_mode) if directory else stat.S_ISREG(s.st_mode))
            or s.st_uid!=writer or s.st_gid!=group
            or (stat.S_IMODE(s.st_mode)&0o700)!=owner<<6
            or s.st_mode&0o007
            or s.st_mode&(stat.S_ISUID|stat.S_ISVTX)
            or (not directory and (s.st_nlink!=1 or s.st_mode&stat.S_ISGID))):
        raise Blocked("SHARED_ORIGINAL_IDENTITY_INVALID")
    if directory:
        default=acl_entries(fd,"system.posix_acl_default")
        if default and sorted(default)!=sorted(expected_shared_acl(reader)):
            raise Blocked("SHARED_ORIGINAL_DEFAULT_ACL_INVALID")
    entries=acl_entries(fd)
    if not entries:
        if s.st_mode&0o070:
            raise Blocked("SHARED_ORIGINAL_ACL_INVALID")
        return 0
    base={(1,owner,ACL_UNDEFINED_ID),(4,0,ACL_UNDEFINED_ID),(32,0,ACL_UNDEFINED_ID)}
    if len(entries)!=5 or not base.issubset(set(entries)):
        raise Blocked("SHARED_ORIGINAL_ACL_INVALID")
    named=[p for tag,p,ident in entries if tag==2 and ident==reader and 0<=p<=7]
    masks=[p for tag,p,ident in entries if tag==16 and ident==ACL_UNDEFINED_ID and 0<=p<=7]
    if len(named)!=1 or len(masks)!=1:
        raise Blocked("SHARED_ORIGINAL_ACL_INVALID")
    return named[0]&masks[0]

def grant_shared_original(fd, writer, reader, group, directory):
    effective=shared_original_access(fd,writer,reader,group,directory)
    # Keep an already authorized writable directory; never add write on a new
    # hash directory. Original file content is exposed read-only to HTTP.
    if (directory and effective in (5,7)) or (not directory and effective==4):
        return
    mode="r-x" if directory else "r--"
    subprocess.run(["/usr/bin/setfacl","-m",f"u:{reader}:{mode},m::{mode}","--",f"/proc/self/fd/{fd}"],
                   pass_fds=(fd,),stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,
                   check=True,timeout=10)
    if shared_original_access(fd,writer,reader,group,directory)!=(5 if directory else 4):
        raise Blocked("SHARED_ORIGINAL_ACL_VERIFY_FAILED")

def publish_shared_original(rootfd, key, writer, reader, group):
    match=re.fullmatch(r"originals/([0-9a-f]{2})/([0-9a-f]{64})",key)
    if not match or match[1]!=match[2][:2]:
        raise Blocked("SHARED_ORIGINAL_KEY_INVALID")
    assert_shared_root(rootfd,writer,reader,group)
    descriptors=[]
    try:
        parent=os.open("originals",DIR_FLAGS,dir_fd=rootfd);descriptors.append(parent)
        prefix=os.open(match[1],DIR_FLAGS,dir_fd=parent);descriptors.append(prefix)
        fd=os.open(match[2],FILE_FLAGS,dir_fd=prefix);descriptors.append(fd)
        # Validate all descriptors before changing any ACL. Do not repair
        # root-owned historical files or paths with unknown grants.
        for directory in (parent,prefix):
            shared_original_access(directory,writer,reader,group,True)
        shared_original_access(fd,writer,reader,group,False)
        before=os.fstat(fd)
        if before.st_size>26214400:
            raise Blocked("SHARED_ORIGINAL_SIZE_INVALID")
        digest=hashlib.sha256()
        total=0
        with os.fdopen(os.dup(fd),"rb") as stream:
            for chunk in iter(lambda:stream.read(1048576),b""):
                total+=len(chunk)
                if total>26214400:
                    raise Blocked("SHARED_ORIGINAL_SIZE_INVALID")
                digest.update(chunk)
        after=os.fstat(fd)
        if (total!=before.st_size or before.st_size!=after.st_size
                or before.st_mtime_ns!=after.st_mtime_ns or before.st_ctime_ns!=after.st_ctime_ns
                or digest.hexdigest()!=match[2]):
            raise Blocked("SHARED_ORIGINAL_INTEGRITY_INVALID")
        for directory in (parent,prefix):
            grant_shared_original(directory,writer,reader,group,True)
        grant_shared_original(fd,writer,reader,group,False)
    finally:
        for fd in reversed(descriptors):
            os.close(fd)

def shared_storage_cli():
    # Invoked by the existing unprivileged PHP importer, not by root. The
    # release copy may be deploy-writable; no root code is loaded from it.
    writer,reader,group=shared_identities()
    if (os.getuid()!=writer or os.geteuid()!=writer or os.getgid()!=group or os.getegid()!=group
            or os.environ.get("OFFICE_BASE_PATH")!="/office-test" or os.environ.get(SHARED_MODE)!="enabled"):
        raise Blocked("SHARED_STORAGE_CLI_SCOPE_INVALID")
    args=sys.argv[1:]
    if args!=["--shared-storage-check"] and not (len(args)==2 and args[0]=="--shared-storage-original"):
        raise Blocked("SHARED_STORAGE_CLI_SCOPE_INVALID")
    fd=open_shared_root(writer,reader,group)
    try:
        if len(args)==2:
            publish_shared_original(fd,args[1],writer,reader,group)
        print("MAIL_SHARED_STORAGE=PASS")
    finally:
        os.close(fd)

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
    if env.get(SHARED_MODE)=="enabled":
        fd=open_shared_root(*shared_identities())
        os.close(fd)
    elif storage.st_uid!=user.pw_uid or storage.st_mode & 0o077:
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
        if sys.argv[1:2] in (["--shared-storage-check"],["--shared-storage-original"]):
            shared_storage_cli()
        else:
            main()
    except Blocked as exc:
        print("MAIL_IMPORT_RUNTIME_ERROR="+str(exc),file=sys.stderr)
        sys.exit(2)
    except (OSError,ValueError,KeyError,subprocess.SubprocessError):
        print("MAIL_IMPORT_RUNTIME_ERROR=SYSTEM_PREFLIGHT_FAILED",file=sys.stderr)
        sys.exit(2)
