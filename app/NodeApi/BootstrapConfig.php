<?php

namespace App\NodeApi;

use App\Models\Node;

/**
 * Startup attachment for the self-built Go agent.
 *
 * It carries only what the panel is allowed to hand out. The gRPC control
 * secret, the Reality private key and every member identity stay on the node
 * (they arrive from the panel at runtime), so this document is safe to download
 * and cannot be pasted into another node's backend by accident.
 */
class BootstrapConfig
{
    public const string BACKEND_PROTOCOL = 'nanmonee-node-v1';

    public const string KERNEL = 'singbox';

    /** Every node instance writes into its own StateDirectory. */
    public const string DATA_DIR = '/var/lib/nanmonee-node';

    public function make(Node $node, string $url): array
    {
        return [
            'panel' => [
                'url' => $url,
                'token' => $node->api_key,
                'node_id' => $node->id,
                'protocol' => $node->protocol->value,
            ],
            'agent' => [
                'backend_protocol' => self::BACKEND_PROTOCOL,
                'kernel' => self::KERNEL,
            ],
            'traffic' => ['data_dir' => self::dataDir($node)],
        ];
    }

    /**
     * A process serves one node identity. The directory is keyed by node ID,
     * so two nodes on one VPS never share a queue or single-writer lock even
     * when they speak the same protocol.
     */
    public static function dataDir(Node $node): string
    {
        return self::DATA_DIR.'/'.$node->id;
    }
}
