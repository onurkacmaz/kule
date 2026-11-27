<?php

namespace Features\Monitoring\Shared\Enums;

enum MonitorType: string
{
    // The application requests the URL on every interval.
    case HTTP = 'http';

    // The application runs an ordered list of HTTP requests.
    case API_FLOW = 'api_flow';

    // An external job pings the monitor's heartbeat URL on every interval.
    case HEARTBEAT = 'heartbeat';

    // The application opens a TCP connection to host:port.
    case TCP = 'tcp';

    // The application resolves a DNS record of the host.
    case DNS = 'dns';

    // The application sends an ICMP echo request to the host.
    case PING = 'ping';

    // The application reads an SMTP banner and performs the EHLO handshake.
    case SMTP = 'smtp';

    // The application sends a UDP datagram and optionally checks its reply.
    case UDP = 'udp';

    // The application calls the standard gRPC health service.
    case GRPC = 'grpc';

    // The application asks the browser runner to load the page in headless
    // Chromium and walk the monitor's declarative steps.
    case BROWSER = 'browser';

    // An external tool posts alerts to the monitor's inbound URL.
    case INBOUND = 'inbound';
}
