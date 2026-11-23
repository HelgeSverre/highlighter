-- A tiny LRU cache.
local Cache = {}
Cache.__index = Cache

--[[
  Entries are kept in a plain table and an order list;
  the least recently used key is evicted first.
]]
function Cache.new(capacity)
  local self = setmetatable({}, Cache)
  self.capacity = capacity or 16
  self.values, self.order = {}, {}
  return self
end

local function touch(order, key)
  for index, existing in ipairs(order) do
    if existing == key then
      table.remove(order, index)
      break
    end
  end
  order[#order + 1] = key
end

function Cache:set(key, value)
  if self.values[key] == nil and #self.order >= self.capacity then
    local oldest = table.remove(self.order, 1)
    self.values[oldest] = nil
  end
  self.values[key] = value
  touch(self.order, key)
end

function Cache:get(key)
  local value = self.values[key]
  if value ~= nil then touch(self.order, key) end
  return value
end

local cache = Cache.new(2)
cache:set("a", 1); cache:set("b", 2.5); cache:set("c", 0xFF)
print(cache:get("a"), cache:get("c"), "done\n", [[raw
text]], not cache:get("b") and true or false)
