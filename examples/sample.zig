//! A small inventory tracker.
// The standard library is the only dependency.
const std = @import("std");
const Allocator = std.mem.Allocator;

/// Everything that can go wrong while loading.
pub const LoadError = error{ OutOfMemory, BadRecord, Truncated };

pub const Kind = enum(u8) {
    tool,
    part = 0x10,
    other = 0b1111_0000,

    pub fn label(self: Kind) []const u8 {
        return switch (self) {
            .tool => "tool",
            .part => "part",
            .other => "other",
        };
    }
};

const Item = struct {
    id: u32,
    kind: Kind = .other,
    weight: f64 = 0.5,
    flags: u3 = 0,
    tag: ?[]const u8 = null,
};

const banner =
    \\inventory v1.0
    \\  "quoted" and \n untouched
;

pub fn parseId(text: []const u8) LoadError!u32 {
    var total: u32 = 0;
    for (text) |c| {
        if (c < '0' or c > '9') return error.BadRecord;
        total = total * 10 + (c - '0');
    }
    return total;
}

fn sum(comptime T: type, values: []const T) T {
    var acc: T = 0;
    for (values) |v| acc += v;
    return acc;
}

pub fn main() !void {
    var gpa = std.heap.GeneralPurposeAllocator(.{}){};
    defer _ = gpa.deinit();
    const allocator = gpa.allocator();

    var list = std.ArrayList(Item).init(allocator);
    defer list.deinit();
    errdefer list.clearAndFree();

    try list.append(.{ .id = 7, .kind = .tool, .tag = "saw" });
    const limit: usize = 1_000_000;
    const mask: u21 = 0o777;
    const ratio = 1.5e-3;
    const big: i128 = @intCast(limit);

    const found = blk: {
        for (list.items) |item| {
            if (item.id == 7) break :blk item;
        }
        break :blk null;
    };
    const id = parseId("42") catch |err| switch (err) {
        error.BadRecord => 0,
        else => return err,
    };
    const name = found.?.tag orelse "none";
    std.debug.print("{s} {d} {x} {d}\n{s}\n", .{ name, id, mask, big, banner });
    _ = ratio;
    _ = sum(u32, &.{ 1, 2, 3 });
}

test "parseId reads digits" {
    try std.testing.expectEqual(@as(u32, 42), try parseId("42"));
    try std.testing.expectError(error.BadRecord, parseId("4x"));
}
