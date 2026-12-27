"""Resolve compiled APK resources by SDK resource-table identity, not assumed ZIP names."""
import re
from pathlib import PurePosixPath

PACKAGE = 'test.market.androidpilot'


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def reference(xml, attribute):
    pattern = r'^\s*A: ' + re.escape(attribute) + r'(?:\(0x[0-9a-fA-F]+\))?=(@0x[0-9a-fA-F]{8})\s*$'
    values = re.findall(pattern, xml, re.M)
    require(len(values) == 1, 'Expected exactly one compiled reference: ' + attribute)
    return values[0][1:].lower()


def file_resource(table, resource_id, name, kind):
    # aapt2 Debug::PrintTable emits package, resource ID/name and configured file values.
    # https://android.googlesource.com/platform/frameworks/base/+/refs/heads/main/tools/aapt2/Debug.cpp
    headers = list(re.finditer(r'^Package name=(\S+) id=([0-9a-fA-F]{2})\s*$', table, re.M))
    packages = [m for m in headers if m.group(1) == PACKAGE and m.group(2).lower() == '7f']
    require(len(packages) == 1 and resource_id.startswith('0x7f'), 'Wrong resource package')
    package = packages[0]
    end = next((h.start() for h in headers if h.start() > package.start()), len(table))
    block = table[package.end():end]
    entries = list(re.finditer(r'^\s*resource (0x[0-9a-fA-F]{8}) (\S+)(?: [^\n]*)?$', block, re.M))
    matches = [e for e in entries if e.group(1).lower() == resource_id or e.group(2) == name]
    require(len(matches) == 1 and matches[0].group(1).lower() == resource_id and matches[0].group(2) == name,
            'Resource identity mismatch: ' + name)
    entry = matches[0]
    end = next((e.start() for e in entries if e.start() > entry.start()), len(block))
    body = block[entry.end():end]
    # One unqualified configuration, no alternate configuration, ref or alias.
    values = [line.strip() for line in body.splitlines() if line.strip().startswith('(')]
    require(len(values) == 1, 'Resource must have exactly one default value: ' + name)
    match = re.fullmatch(r'\(\) \(file\) (res/[^\s]+)(?: type=(\S+))?', values[0])
    require(match is not None, 'Expected default APK file resource: ' + name)
    path, actual_kind = match.groups()
    require(actual_kind == kind, 'Unexpected resource type: ' + name)
    require(not any(part in ('', '.', '..') for part in path.split('/')) and '\\' not in path
            and str(PurePosixPath(path)) == path, 'Unsafe resource path')
    return path


def network_ca_reference(xml):
    elements = re.findall(r'^([ \t]*)E: ([^\s(]+)', xml, re.M)
    require([name for _, name in elements] == ['network-security-config', 'base-config', 'trust-anchors', 'certificates']
            and [len(indent) - len(elements[0][0]) for indent, _ in elements] == [0, 2, 4, 6],
            'Unexpected APK TLS policy structure')
    attributes = [line.strip() for line in xml.splitlines() if line.strip().startswith('A: ')]
    require(len(attributes) == 2 and re.fullmatch(r'A: cleartextTrafficPermitted(?:\(0x[0-9a-fA-F]+\))?=\(type 0x12\)0x0', attributes[0]),
            'Cleartext or unexpected TLS policy attribute')
    return reference(xml, 'src')


def unique_member(archive, path):
    require(archive.namelist().count(path) == 1 and 0 < archive.getinfo(path).file_size <= 1024 * 1024,
            'Missing, duplicate or unbounded APK resource: ' + path)
