<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc;

use Google\Protobuf\Any;
use Google\Protobuf\DescriptorPool;
use Google\Protobuf\Internal\Message;

/**
 * One error detail: a protobuf message attached to an error, kept as its
 * fully-qualified type name and its binary encoding (like google.protobuf.Any).
 */
final class ErrorDetail
{
    /**
     * @param string $type  Fully-qualified protobuf type name, such as "google.rpc.RetryInfo".
     * @param string $value The message in the protobuf binary format.
     * @param mixed  $debug The "debug" JSON a Connect server may send along. Never needed to decode the detail.
     */
    public function __construct(
        public readonly string $type,
        public readonly string $value,
        public readonly mixed $debug = null,
    ) {
    }

    /**
     * Wraps a generated message class instance.
     */
    public static function fromMessage(Message $message): self
    {
        $type = self::typeName(get_class($message));
        if ($type === null) {
            throw new \InvalidArgumentException('Not a generated protobuf message: '.get_class($message));
        }

        return new self($type, $message->serializeToString());
    }

    /**
     * The fully-qualified protobuf name of a generated message class, or null.
     *
     * @param class-string $class
     */
    public static function typeName(string $class): ?string
    {
        if (! is_subclass_of($class, Message::class)) {
            return null;
        }
        try {
            new $class(); // the constructor adds the class's file to the descriptor pool

            return (string) DescriptorPool::getGeneratedPool()->getDescriptorByClassName($class)->getFullName();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Decodes the detail into its generated message class. Returns null when
     * no class for the type is loaded (its GPBMetadata file was never
     * initialised) or the bytes do not decode.
     */
    public function unpack(): ?Message
    {
        $any = new Any();
        $any->setTypeUrl('type.googleapis.com/'.$this->type);
        $any->setValue($this->value);
        try {
            return $any->unpack();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether this detail holds a message of the given generated class.
     *
     * @param class-string<Message> $class
     */
    public function is(string $class): bool
    {
        return class_exists($class) && self::typeName($class) === $this->type;
    }
}
