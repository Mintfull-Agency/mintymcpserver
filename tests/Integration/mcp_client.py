"""Minimal MCP client shared by smoke.py and integration.py (standard library only).

Both scripts run with python3 -I, which leaves their own folder out of sys.path: they add it
before importing this module.
"""
import json, re, urllib.error, urllib.request

PROTOCOL_VERSION = '2025-06-18'


def post(base, key, method, params, timeout=120):
    """Sends one JSON-RPC request to the MCP endpoint of the shop and returns the decoded answer.

    Raises ValueError, with the start of the body, when the answer is not JSON (a PHP fatal
    error page, a gateway timeout...).
    """
    req = urllib.request.Request(
        base.rstrip('/') + '/module/mintymcpserver/mcp',
        data=json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params}).encode(),
        headers={'Authorization': 'Bearer ' + key, 'Content-Type': 'application/json',
                 'Accept': 'application/json, text/event-stream', 'MCP-Protocol-Version': PROTOCOL_VERSION})
    try:
        body = urllib.request.urlopen(req, timeout=timeout).read().decode()
    except urllib.error.HTTPError as e:
        body = e.read().decode()
    try:
        return json.loads(body)
    except ValueError:
        raise ValueError(f'not JSON: {body[:300]!r}') from None


def is_internal(result, text):
    """True when a tool error is a module crash (internal_error, or a message with a log reference),
    not a refusal the tool meant."""
    error = (result.get('structuredContent') or {}).get('error') or {}
    return error.get('code') == 'internal_error' or re.search(r'\(reference [0-9a-f]+\)', text) is not None
