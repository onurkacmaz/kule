import { describe, expect, it } from "vitest";

import { isBlockedAddress, isBlockedHost } from "../src/netGuard.js";

describe("isBlockedAddress", () => {
  it.each([
    "127.0.0.1",
    "127.1.2.3",
    "10.0.0.5",
    "169.254.169.254",
    "::1",
    "fd00::1",
    "0.0.0.0",
    "10.255.255.255",
    "172.16.0.1",
    "172.31.255.255",
    "192.168.1.1",
    "192.0.0.8",
    "192.0.2.1",
    "198.18.0.1",
    "198.51.100.1",
    "203.0.113.1",
    "224.0.0.1",
    "240.0.0.1",
    "100.64.0.1",
    "::",
    "::ffff:10.0.0.5",
    "::ffff:127.0.0.1",
    "fc00::1",
    "fe80::1",
    "ff02::1",
  ])("blocks %s", (ip) => {
    expect(isBlockedAddress(ip)).toBe(true);
  });

  it.each(["8.8.8.8", "1.1.1.1", "93.184.216.34", "172.32.0.1", "2606:4700::1111", "2620:fe::fe"])(
    "allows the public address %s",
    (ip) => {
      expect(isBlockedAddress(ip)).toBe(false);
    },
  );

  it("blocks the documentation range", () => {
    expect(isBlockedAddress("2001:db8:1::1")).toBe(true);
  });

  it.each(["", "not-an-ip", "999.1.1.1", "10.0.0.256"])("blocks the invalid input %s", (ip) => {
    expect(isBlockedAddress(ip)).toBe(true);
  });
});

describe("isBlockedHost", () => {
  it.each(["localhost", "api.localhost", "db.internal", "printer.local", "127.0.0.1", "169.254.169.254", "[::1]"])(
    "blocks %s",
    (host) => {
      expect(isBlockedHost(host)).toBe(true);
    },
  );

  it.each(["example.com", "status.example.com", "8.8.8.8"])("allows %s", (host) => {
    expect(isBlockedHost(host)).toBe(false);
  });
});
