import { isIP } from "node:net";

/**
 * The runner's SSRF guard, mirroring the Laravel side's `UrlGuard`: a browser
 * check may only reach public addresses. Everything private, loopback,
 * link-local, CGNAT, benchmark, documentation or reserved is refused.
 */

/** [network, mask] as 32-bit unsigned integers. */
const BLOCKED_IPV4: readonly (readonly [number, number])[] = [
  [0x00000000, 0xff000000], // 0.0.0.0/8 "this network"
  [0x0a000000, 0xff000000], // 10.0.0.0/8 private
  [0x64400000, 0xffc00000], // 100.64.0.0/10 shared (CGNAT)
  [0x7f000000, 0xff000000], // 127.0.0.0/8 loopback
  [0xa9fe0000, 0xffff0000], // 169.254.0.0/16 link-local, incl. cloud metadata
  [0xac100000, 0xfff00000], // 172.16.0.0/12 private
  [0xc0000000, 0xffffff00], // 192.0.0.0/24 IETF protocol assignments
  [0xc0000200, 0xffffff00], // 192.0.2.0/24 TEST-NET-1
  [0xc0a80000, 0xffff0000], // 192.168.0.0/16 private
  [0xc6120000, 0xfffe0000], // 198.18.0.0/15 benchmarking
  [0xc6336400, 0xffffff00], // 198.51.100.0/24 TEST-NET-2
  [0xcb007100, 0xffffff00], // 203.0.113.0/24 TEST-NET-3
  [0xe0000000, 0xf0000000], // 224.0.0.0/4 multicast
  [0xf0000000, 0xf0000000], // 240.0.0.0/4 reserved
];

function ipv4ToLong(ip: string): number {
  const parts = ip.split(".");

  if (parts.length !== 4) {
    return -1;
  }

  let long = 0;

  for (const part of parts) {
    const value = Number(part);

    if (!Number.isInteger(value) || value < 0 || value > 255) {
      return -1;
    }

    long = long * 256 + value;
  }

  return long;
}

function isBlockedIpv4(long: number): boolean {
  if (long < 0) {
    return true;
  }

  return BLOCKED_IPV4.some(([network, mask]) => (long & mask) === (network & mask));
}

/**
 * The 128 bits of an IPv6 literal as [high 64 bits, low 64 bits], with "::"
 * expanded and an embedded IPv4 tail turned into its two groups. Returns null
 * for anything that is not a well-formed IPv6 address.
 */
function expandIpv6(ip: string): [bigint, bigint] | null {
  const chunks = ip.split("::");

  if (chunks.length > 2) {
    return null;
  }

  const leftHalf = chunks[0] === "" || chunks[0] === undefined ? [] : (chunks[0] as string).split(":");
  const rightHalf =
    chunks.length === 2 && chunks[1] !== undefined
      ? chunks[1] === ""
        ? []
        : (chunks[1] as string).split(":")
      : null;
  const halves = rightHalf === null ? [leftHalf] : [leftHalf, rightHalf];
  const groups: number[] = [];

  for (let halfIndex = 0; halfIndex < halves.length; halfIndex++) {
    const half = halves[halfIndex] as string[];

    for (let index = 0; index < half.length; index++) {
      const raw = half[index] as string;

      if (raw.includes(".")) {
        // An embedded IPv4 tail ("::ffff:10.0.0.5") fills the last two groups.
        const ipv4 = ipv4ToLong(raw);
        const isLast = halfIndex === halves.length - 1 && index === half.length - 1;

        if (ipv4 < 0 || !isLast) {
          return null;
        }

        groups.push((ipv4 >>> 16) & 0xffff, ipv4 & 0xffff);
        continue;
      }

      if (!/^[0-9a-f]{1,4}$/.test(raw) || groups.length >= 8) {
        return null;
      }

      groups.push(parseInt(raw, 16));
    }
  }

  if (rightHalf === null) {
    if (groups.length !== 8) {
      return null;
    }
  } else {
    // "::" stands for at least one zero group.
    const missing = 8 - groups.length;

    if (missing < 1) {
      return null;
    }

    groups.splice(leftHalf.length, 0, ...Array.from({ length: missing }, () => 0));
  }

  const pack = (start: number): bigint =>
    groups
      .slice(start, start + 4)
      .reduce((sum, group) => (sum << 16n) | BigInt(group), 0n);

  return [pack(0), pack(4)];
}

function isBlockedIpv6(ip: string): boolean {
  const expanded = expandIpv6(ip);

  if (!expanded) {
    return true;
  }

  const [high, low] = expanded;
  const first = high >> 48n; // the first hextet, fe80 in fe80::1

  // The unspecified and the loopback address.
  if (high === 0n && (low === 0n || low === 1n)) {
    return true;
  }

  // IPv4-mapped (::ffff:0:0/96) inherits the IPv4 rules.
  if (high === 0n && low >> 32n === 0xffffn) {
    return isBlockedIpv4(Number(low & 0xffffffffn));
  }

  // fc00::/7 unique local, fe80::/10 link-local, ff00::/8 multicast,
  // 2001:db8::/32 documentation.
  return (
    (first & 0xfe00n) === 0xfc00n ||
    (first & 0xffc0n) === 0xfe80n ||
    (first & 0xff00n) === 0xff00n ||
    (first === 0x2001n && ((high >> 32n) & 0xffffn) === 0x0db8n)
  );
}

/**
 * Whether the given address must never be reached: anything that is not a
 * public IP is refused, invalid input included.
 */
export function isBlockedAddress(address: string): boolean {
  const ip = address.trim().replace(/^\[/, "").replace(/\]$/, "");

  if (ip === "") {
    return true;
  }

  if (isIP(ip) === 4) {
    return isBlockedIpv4(ipv4ToLong(ip));
  }

  if (isIP(ip) === 6) {
    return isBlockedIpv6(ip);
  }

  return true;
}

/**
 * Whether a request to the given host name is refused before even resolving
 * it: the names that never carry anything public, and blocked IP literals.
 * Callers resolve every other name and check each of its addresses.
 */
export function isBlockedHost(host: string): boolean {
  const name = host.trim().toLowerCase().replace(/\.$/, "").replace(/^\[/, "").replace(/\]$/, "");

  if (isIP(name) !== 0) {
    return isBlockedAddress(name);
  }

  return (
    name === "localhost" ||
    name.endsWith(".localhost") ||
    name.endsWith(".internal") ||
    name.endsWith(".local")
  );
}
