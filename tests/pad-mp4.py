"""Put an MP4's existing metadata beyond the old 8 MiB server cap, without changing its samples."""
from pathlib import Path
import struct
import sys

file = Path(sys.argv[1])
data = file.read_bytes()
offset = 0
while offset + 8 <= len(data):
    size, kind = struct.unpack_from('>I4s', data, offset)
    assert 8 <= size <= len(data) - offset
    if kind == b'moov':
        assert b'mdat' in data[:offset], 'Expected a non-fast-start MP4 from FFmpeg'
        padding = 9 * 1024 * 1024
        file.write_bytes(data[:offset] + struct.pack('>I4s', padding, b'free') + bytes(padding - 8) + data[offset:])
        break
    offset += size
else:
    raise ValueError('No MP4 metadata atom found')
