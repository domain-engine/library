#!/usr/bin/env python3
"""
Documentation checks for README.md, docs/ and spec/:

1. every relative link and anchor resolves;
2. docs/ never links into spec/ (end-user pages stay self-contained);
3. no run of 8 words is repeated across pages (ballast) — listed for review, as some overlap is intended
   (README taste example, glossary, quoted error messages).

Usage: python3 spec/tools/check-docs.py
"""
import collections
import glob
import os
import re
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))


def pages() -> list[str]:
    return ['README.md'] + sorted(glob.glob('docs/**/*.md', recursive=True)) + sorted(glob.glob('spec/**/*.md', recursive=True))


def anchors(path: str) -> set[str]:
    text = open(path).read()
    found = set(re.findall(r'<a id="([^"]+)"></a>', text))
    for heading in re.findall(r'^#+ (.+)$', text, re.M):
        found.add(re.sub(r'[^\w\- ]', '', heading.lower()).strip().replace(' ', '-'))
    return found


def broken_links() -> list[str]:
    problems = []
    for page in pages():
        for target in re.findall(r'\]\(([^)]+)\)', open(page).read()):
            if target.startswith(('http', 'mailto')):
                continue
            path, _, anchor = target.partition('#')
            full = os.path.normpath(os.path.join(os.path.dirname(page), path)) if path else page
            if not os.path.exists(full):
                problems.append(f'{page}: missing {target}')
            elif anchor and full.endswith('.md') and anchor not in anchors(full):
                problems.append(f'{page}: missing anchor {target}')
            elif page.startswith('docs/') and full.startswith('spec'):
                problems.append(f'{page}: end-user page links into spec: {target}')
    return problems


def repeated_runs(length: int = 8) -> dict[tuple[str, ...], list[str]]:
    seen = collections.defaultdict(set)
    for page in pages():
        text = re.sub(r'```.*?```', '', open(page).read(), flags=re.S)
        words = re.findall(r"[\w'#\[\]@$-]+", re.sub(r'\]\([^)]*\)', ']', text).lower())
        for i in range(len(words) - length + 1):
            seen[' '.join(words[i:i + length])].add(page)
    shared = collections.defaultdict(list)
    for run, where in seen.items():
        if len(where) > 1:
            shared[tuple(sorted(where))].append(run)
    return shared


def main() -> int:
    os.chdir(ROOT)
    problems = broken_links()
    print('\n'.join(problems) or 'links: ok')
    for where, runs in repeated_runs().items():
        print(f'repeated ({len(runs)}x) in {" & ".join(where)}: "{runs[0]}"')
    return 1 if problems else 0


if __name__ == '__main__':
    sys.exit(main())
