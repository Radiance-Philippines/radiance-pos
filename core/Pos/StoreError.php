<?php
namespace Radiance\Pos;

/** A write the shop's file refuses (a value beyond its column, a missing NOT NULL): the whole save is undone */
final class StoreError extends \RuntimeException
{
}
