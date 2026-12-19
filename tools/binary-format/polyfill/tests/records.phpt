--TEST--
BinaryFormat compiles field types and preserves keys, nulls and offsets
--FILE--
<?php
$fields = [
    'id' => 'int', 'name' => 'string', 'flag' => '=yes', 4 => 'float',
    'code' => 'int16_be', 'delta' => 'int32_be', 'high' => 'uint32_be',
    'low' => 'int64_be', 'x' => 'float32_be', 'y' => 'float64_be', 'note' => 'string',
];
$values = ['-42', "a\0b", 'yes', '3.50', pack('n', -1), pack('N', -20), pack('N', -1),
    pack('J', PHP_INT_MIN), pack('G', 1.25), pack('E', 1.1), null];
$expected = array_combine(array_keys($fields), [-42, "a\0b", true, 3.5, -1, -20, 4294967295, PHP_INT_MIN, 1.25, 1.1, null]);
foreach (['C' => 255, 'n' => 65535, 'v' => 65535, 'N' => 0xffffffff, 'V' => 0xffffffff] as $width => $null) {
    foreach (['C', 'n', 'v', 'N', 'V'] as $count) {
        $format = new BinaryFormat($fields, $width, $null, $count);
        $record = pack($count, count($fields));
        foreach ($values as $value) {
            $record .= pack($width, $value === null ? $null : strlen($value)) . $value;
        }
        if ($format->unpack($record) !== $expected ||
            $format->unpackAll(['skip', $record, $record], 1) !== [$expected, $expected] ||
            $format->unpackAll([$record], 1) !== []) {
            throw new Exception("Mismatch for $width and $count");
        }
    }
}
$format = new BinaryFormat(['string', 'int', 'int'], 'C');
var_dump($format->unpack("\0\x14-9223372036854775808\x139223372036854775807"));
var_dump(unpack_uint32_be("x\xff\xff\xff\xff", 1));
?>
--EXPECT--
array(3) {
  [0]=>
  string(0) ""
  [1]=>
  int(-9223372036854775808)
  [2]=>
  int(9223372036854775807)
}
int(4294967295)
