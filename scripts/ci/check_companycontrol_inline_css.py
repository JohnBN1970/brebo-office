#!/usr/bin/env python3
"""Read-only CompanyControl source guard; compare inline styling against PR base."""
from collections import Counter
from pathlib import PurePosixPath
import argparse
import re
import subprocess
import sys

ROOTS = ('office-independent/', 'packages/', 'integration-api/', 'ios/', 'android/')
EXTENSIONS = {'.php', '.phtml', '.html', '.htm', '.twig', '.js', '.jsx', '.ts', '.tsx', '.vue', '.svelte', '.inc'}
EXCLUDED = {'tests', 'test', 'fixtures', 'docs', 'vendor', 'node_modules', 'dist', 'build', 'coverage', '.git', '__tests__'}
# Match complete style elements first; include lone opening elements as well.
BLOCK = re.compile(r'<style\b[^>]*>(?:[\s\S]*?</style\s*>)?', re.I)
# Source-level HTML/JSX tags, including quoted attribute values and multiline tags.
TAG = re.compile(r'''<[a-zA-Z][\w:.-]*(?=[\s/>])(?:[^<>"']|"[^"]*"|'[^']*')*>''')
ATTR = re.compile(r'''(?<![\w:-])(?:style|:style|v-bind:style)\s*=\s*(?:"[^"]*"|'[^']*'|\{\{[\s\S]*?\}\}|\{[^}]*\}|[^\s>]+)''', re.I)
# Common programmatic CSS injection. Pure SVG geometry attributes are not CSS.
JS = re.compile(r'''(?:\.setAttribute\s*\(\s*["']style["']|\.createElement\s*\(\s*["']style["']|\.style\s*\.\s*(?:setProperty\s*\(|cssText\s*=|[\w$]+\s*=(?!=))|\.style\s*\[[^\]\n]+\]\s*=(?!=))[^\n]*''', re.I)


def in_scope(path):
    p = PurePosixPath(path)
    return (path.startswith(ROOTS) and p.suffix.lower() in EXTENSIONS
            and not EXCLUDED.intersection(p.parts)
            and not re.search(r'\.(?:test|spec|min)\.[^.]+$', p.name, re.I))


def occurrences(source):
    hits = []
    for match in BLOCK.finditer(source):
        hits.append(('style-block', match.group(), match.start()))
    for tag in TAG.finditer(source):
        for attr in ATTR.finditer(tag.group()):
            hits.append(('style-attribute', attr.group(), tag.start() + attr.start()))
    for match in JS.finditer(source):
        hits.append(('style-injection', match.group(), match.start()))
    return sorted(hits, key=lambda hit: hit[2])


def additions(before, after):
    remaining = Counter((kind, value) for kind, value, _ in occurrences(before))
    result = []
    for kind, value, pos in occurrences(after):
        key = (kind, value)
        if remaining[key]:
            remaining[key] -= 1
        else:
            result.append((kind, after.count('\n', 0, pos) + 1))
    return result


def git(*args):
    return subprocess.check_output(['git', *args])


def paths_at(ref):
    return {p for p in git('ls-tree', '-r', '--name-only', '-z', ref).decode('utf-8').split('\0') if p}


def source_at(ref, path):
    return git('show', f'{ref}:{path}').decode('utf-8', errors='replace')


def compare(base, head):
    # Never substitute a guessed base or silently skip missing Git objects.
    old_paths = paths_at(base)
    new_paths = git('diff', '--name-only', '-z', '--no-renames', '--diff-filter=AMT', base, head, '--').decode('utf-8').split('\0')
    count = 0
    failed = False
    for path in sorted(p for p in new_paths if in_scope(p)):
        count += 1
        before = source_at(base, path) if path in old_paths else ''
        after = source_at(head, path)
        for kind, line in additions(before, after):
            failed = True
            print(f'{path}:{line}: new or changed {kind}; use an existing external stylesheet')
    print(f'COMPANYCONTROL_INLINE_CSS={"FAIL" if failed else "PASS"} files_checked={count}')
    return int(failed)


def inventory(head):
    total = Counter()
    count = 0
    for path in sorted(p for p in paths_at(head) if in_scope(p)):
        count += 1
        hits = Counter(kind for kind, _, _ in occurrences(source_at(head, path)))
        if hits:
            print(f'{path}: ' + ', '.join(f'{k}={v}' for k, v in sorted(hits.items())))
            total.update(hits)
    print(f'COMPANYCONTROL_CSS_INVENTORY files_checked={count} ' + ', '.join(f'{k}={v}' for k, v in sorted(total.items())))
    return 0


def self_test():
    existing = '<div style="color:red">old</div><style>.a {color:red}</style>'
    assert not additions(existing, '\n' + existing)
    assert not additions(existing, '<div class="a">new</div>')
    assert additions(existing, existing.replace('color:red', 'color:blue', 1)) == [('style-attribute', 1)]
    assert additions(existing, existing + '\n' + existing.split('<style>')[0]) == [('style-attribute', 2)]
    assert additions('', '<div\n STYLE = "color:red">') == [('style-attribute', 2)]
    assert additions('', '<style media="screen">.a{color:red}</style>') == [('style-block', 1)]
    assert additions('<style>.a{color:red}</style>', '<style>.a{color:blue}</style>') == [('style-block', 1)]
    assert additions('', '<div style=color:red>') == [('style-attribute', 1)]
    assert additions('', '<div style={{color: "red"}}>') == [('style-attribute', 1)]
    assert additions('', '<div :style="colorMap">') == [('style-attribute', 1)]
    assert additions('', 'el.setAttribute("style", "color:red");') == [('style-injection', 1)]
    assert additions('', 'el.style.color = "red";') == [('style-injection', 1)]
    assert additions('', 'el.style.setProperty("--foo", value);') == [('style-injection', 1)]
    assert not additions('', '<link rel="stylesheet" href="/office-test/assets/office-forms.css"><div data-style="x" class="a">')
    assert not additions('', '<svg><circle cx="20" cy="30" r="4"/></svg>')
    assert in_scope('office-independent/public/new.php')
    assert in_scope('office-independent/src/Project/Panel.php')
    assert not in_scope('office-independent/tests/PanelTest.php')
    assert not in_scope('office-independent/resources/office-forms.css')
    print('COMPANYCONTROL_CSS_GUARD_SELF_TEST=PASS')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--base')
    mode.add_argument('--inventory', action='store_true')
    mode.add_argument('--self-test', action='store_true')
    parser.add_argument('--head', default='HEAD')
    args = parser.parse_args()
    if args.self_test:
        self_test()
        return 0
    if args.inventory:
        return inventory(args.head)
    return compare(args.base, args.head)


if __name__ == '__main__':
    sys.exit(main())
