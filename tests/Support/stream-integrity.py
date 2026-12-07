"""Private TCP diagnostics; synthetic payloads only, no application credentials."""

import contextlib
import hashlib
import itertools
import json
import os
from pathlib import Path
import socket
import socketserver
import struct
import tempfile
import threading
import time
import uuid


BLOCK = 65536
MAGIC = b'NMNT27\x00\x01'
HEADER = struct.Struct('!8s16sQQB')
LOCK = threading.Lock()


def record(directory, event):
    directory = Path(directory)
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    event = {'at_ns': time.time_ns(), **event}
    with LOCK:
        fd = os.open(directory / 'events.jsonl', os.O_WRONLY | os.O_CREAT | os.O_APPEND, 0o600)
        with os.fdopen(fd, 'w') as output:
            output.write(json.dumps(event, sort_keys=True) + '\n')


def payload(flow, direction, pattern, offset, length):
    if pattern == 0:
        return (b'x' if direction == 'upload' else b'y') * length
    result = bytearray()
    while length:
        block, start = divmod(offset, BLOCK)
        data = hashlib.shake_256(bytes.fromhex(flow) + direction.encode() + struct.pack('!Q', block)).digest(BLOCK)
        count = min(length, BLOCK - start)
        result.extend(data[start:start + count])
        offset += count
        length -= count
    return bytes(result)


def exact(connection, length):
    result = bytearray()
    while len(result) < length:
        part = connection.recv(length - len(result))
        if not part:
            raise EOFError(f'Expected {length} bytes, received {len(result)}')
        result.extend(part)
    return bytes(result)


def receive(connection, length, flow, direction, pattern, reports):
    digest = hashlib.sha256()
    offset = 0
    while offset < length:
        data = connection.recv(min(BLOCK, length - offset))
        if not data:
            record(reports, {'flow': flow, 'stage': direction, 'status': 'truncated',
                             'expected_bytes': length, 'received_bytes': offset, 'partial_sha256': digest.hexdigest()})
            raise EOFError('Payload truncated; partial digest saved')
        expected = payload(flow, direction, pattern, offset, len(data))
        digest.update(data)
        if data != expected:
            index = next(i for i, (a, b) in enumerate(zip(data, expected)) if a != b)
            event = {'flow': flow, 'stage': direction, 'status': 'mismatch', 'offset': offset + index,
                     'received_bytes': offset + len(data), 'partial_sha256': digest.hexdigest(),
                     'actual_chunk_sha256': hashlib.sha256(data).hexdigest(),
                     'expected_chunk_sha256': hashlib.sha256(expected).hexdigest()}
            # The private sample is bounded; reports exported to docs contain only hashes.
            sample = {**event, 'actual_hex': data[max(0, index - 16):index + 48].hex(),
                      'expected_hex': expected[max(0, index - 16):index + 48].hex()}
            record(reports, event)
            path = Path(reports) / f'{flow}-{direction}-difference.json'
            fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, 'w') as output:
                json.dump(sample, output, indent=2)
            raise ValueError('Payload mismatch; offset, digests and private sample saved')
        offset += len(data)
    return digest.hexdigest()


def send(connection, length, flow, direction, pattern, write_sizes):
    digest = hashlib.sha256()
    offset = 0
    for size in itertools.cycle(write_sizes):
        if offset == length:
            break
        data = payload(flow, direction, pattern, offset, min(size, length - offset))
        connection.sendall(data)
        digest.update(data)
        offset += len(data)
    return digest.hexdigest()


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True

    def __init__(self, address, allowed_ip, reports, legacy=False):
        self.allowed_ip, self.reports, self.legacy = allowed_ip, Path(reports), legacy
        self.reports.mkdir(parents=True, exist_ok=True, mode=0o700)
        super().__init__(address, Handler)


class Handler(socketserver.BaseRequestHandler):
    def handle(self):
        if self.client_address[0] != self.server.allowed_ip:
            return
        connection = self.request
        connection.settimeout(45)
        flow = uuid.uuid4().hex
        try:
            if self.server.legacy:
                upload, download = struct.unpack('!QQ', exact(connection, 16))
                pattern = 0
            else:
                magic, identity, upload, download, pattern = HEADER.unpack(exact(connection, HEADER.size))
                if magic != MAGIC or pattern not in [0, 1]:
                    raise ValueError('Invalid diagnostic header')
                flow = identity.hex()
            if not (0 <= upload <= 1073741824 and 0 <= download <= 1073741824):
                raise ValueError('Payload exceeds diagnostic bound')
            up = receive(connection, upload, flow, 'upload', pattern, self.server.reports)
            down = send(connection, download, flow, 'download', pattern, [BLOCK])
            if not self.server.legacy:
                body = json.dumps({'flow': flow, 'upload_sha256': up, 'download_sha256': down}).encode()
                connection.sendall(struct.pack('!I', len(body)) + body)
            record(self.server.reports, {'flow': flow, 'stage': 'server', 'status': 'ok',
                                        'upload': upload, 'download': download, 'upload_sha256': up, 'download_sha256': down})
        except (OSError, EOFError, ValueError) as error:
            record(self.server.reports, {'flow': flow, 'stage': 'server', 'status': 'error', 'error': type(error).__name__})


def connect(target, port, socks_port=None):
    if socks_port is None:
        return socket.create_connection((target, port), 10)
    connection = socket.create_connection(('127.0.0.1', socks_port), 10)
    try:
        connection.sendall(b'\x05\x01\x00')
        if exact(connection, 2) != b'\x05\x00':
            raise ValueError('SOCKS authentication negotiation failed')
        connection.sendall(b'\x05\x01\x00\x01' + socket.inet_aton(target) + struct.pack('!H', port))
        header = exact(connection, 4)
        if header[:3] != b'\x05\x00\x00':
            raise ConnectionError('SOCKS CONNECT rejected')
        length = {1: 4, 4: 16}.get(header[3])
        if header[3] == 3:
            length = exact(connection, 1)[0]
        if length is None:
            raise ValueError('Invalid SOCKS address type')
        exact(connection, length + 2)
        return connection
    except BaseException:
        connection.close()
        raise


def probe(target, port, reports, *, socks_port=None, upload=32768, download=65536,
          pattern=0, write_sizes=(BLOCK,), legacy=False, name='probe'):
    if not write_sizes or any(size <= 0 or size > BLOCK for size in write_sizes):
        raise ValueError('Invalid write sizes')
    if not (0 <= upload <= 1073741824 and 0 <= download <= 1073741824) or (legacy and pattern != 0):
        raise ValueError('Invalid diagnostic payload')
    flow = uuid.uuid4().hex
    start = time.monotonic()
    try:
        with connect(target, port, socks_port) as connection:
            connection.settimeout(45)
            header = struct.pack('!QQ', upload, download) if legacy else HEADER.pack(MAGIC, bytes.fromhex(flow), upload, download, pattern)
            connection.sendall(header)
            up = send(connection, upload, flow, 'upload', pattern, write_sizes)
            down = receive(connection, download, flow, 'download', pattern, reports)
            if not legacy:
                length = struct.unpack('!I', exact(connection, 4))[0]
                if length > 1024:
                    raise ValueError('Invalid acknowledgement length')
                acknowledgement = json.loads(exact(connection, length))
                if acknowledgement != {'flow': flow, 'upload_sha256': up, 'download_sha256': down}:
                    raise ValueError('Endpoint digests disagree')
            if connection.recv(1) != b'':
                raise ValueError('Unexpected trailing bytes')
        result = {'flow': flow, 'name': name, 'stage': 'client', 'status': 'ok', 'upload': upload,
                  'download': download, 'upload_sha256': up, 'download_sha256': down,
                  'seconds': round(time.monotonic() - start, 3), 'legacy': legacy}
        record(reports, result)
        return result
    except (OSError, EOFError, ValueError) as error:
        record(reports, {'flow': flow, 'name': name, 'stage': 'client', 'status': 'error', 'error': type(error).__name__})
        raise


@contextlib.contextmanager
def serving(address, allowed_ip, reports, legacy=False):
    server = Server(address, allowed_ip, reports, legacy)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        yield server.server_address[1]
    finally:
        server.shutdown()
        server.server_close()
        thread.join()


def self_check():
    import io

    class Fragmented:
        def __init__(self, data):
            self.data = io.BytesIO(data)
            self.sizes = itertools.cycle([1, 7, 16383, 65536])

        def recv(self, length):
            return self.data.read(min(length, next(self.sizes)))

    with tempfile.TemporaryDirectory(prefix='nanmonee-stream-self-') as directory:
        flow = '0' * 32
        data = payload(flow, 'upload', 1, 0, 131073)
        assert receive(Fragmented(data), len(data), flow, 'upload', 1, directory) == hashlib.sha256(data).hexdigest()
        altered = bytearray(data)
        altered[65537] ^= 1
        try:
            receive(Fragmented(altered), len(data), flow, 'upload', 1, directory)
            raise AssertionError('Corrupted payload accepted')
        except ValueError:
            sample = json.loads((Path(directory) / f'{flow}-upload-difference.json').read_text())
            assert sample['offset'] == 65537
        try:
            receive(Fragmented(b'y' * 19), len(data), flow, 'download', 0, directory)
            raise AssertionError('Truncated payload accepted')
        except EOFError:
            events = [json.loads(line) for line in (Path(directory) / 'events.jsonl').read_text().splitlines()]
            assert events[-1]['received_bytes'] == 19
        for legacy in [False, True]:
            with serving(('127.0.0.1', 0), '127.0.0.1', directory, legacy) as port:
                result = probe('127.0.0.1', port, directory, upload=262147, download=262163,
                               pattern=0 if legacy else 1, write_sizes=(1, 7, 16383, BLOCK), legacy=legacy)
                assert result['status'] == 'ok'
        assert all(path.stat().st_mode & 0o777 == 0o600 for path in Path(directory).iterdir())
    print('Self-check passed: fragmented frames, exact offset, truncation, both directions, legacy framing and private evidence.')


if __name__ == '__main__':
    self_check()
