<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Plugin;

use Google\Protobuf\Internal\FileDescriptorProto;

/**
 * Leading comments of services and methods, from the file's source code
 * info, to copy into the generated doc blocks.
 */
final class Comments
{
    /** @var array<string, string> path ("6,0,2,1") to leading comment */
    private array $comments = [];

    public function __construct(FileDescriptorProto $file)
    {
        $info = $file->getSourceCodeInfo();
        if ($info === null) {
            return;
        }
        foreach ($info->getLocation() as $location) {
            $path = [];
            foreach ($location->getPath() as $part) {
                $path[] = (int) $part;
            }
            $comment = (string) $location->getLeadingComments();
            if ($comment !== '') {
                $this->comments[implode(',', $path)] = $comment;
            }
        }
    }

    /**
     * The comment at a descriptor path, made safe for a PHP doc block, or "".
     *
     * @param list<int> $path
     */
    public function for(array $path): string
    {
        $comment = $this->comments[implode(',', $path)] ?? '';
        if ($comment === '') {
            return '';
        }
        $lines = [];
        foreach (explode("\n", rtrim($comment)) as $line) {
            // protoc keeps the space after "//"; drop one leading space.
            $line = str_starts_with($line, ' ') ? substr($line, 1) : $line;
            $lines[] = str_replace(['*/', '@'], ['*&#47;', '&#64;'], $line);
        }

        return implode("\n", $lines);
    }
}
