{-# LANGUAGE LambdaCase #-}
{-# LANGUAGE NumericUnderscores #-}

-- | A small inventory report.
module Inventory
  ( Item (..)
  , Stock
  , restock
  , (<+>)
  ) where

import qualified Data.Map.Strict as Map
import Data.List (foldl', sortOn)
import Data.Maybe (fromMaybe)
import Prelude hiding (lookup)

{- A stock maps item names to counts.
   {- Nested comments are fine. -}
-}
type Stock = Map.Map String Int

data Item = Item
  { itemName :: String   -- ^ the display name
  , itemPrice :: Double
  , itemTag :: Char
  } deriving (Show, Eq)

newtype Report = Report [String]

class Describe a where
  describe :: a -> String

instance Describe Item where
  describe item = itemName item ++ " costs " ++ show (itemPrice item)

infixr 5 <+>
(<+>) :: Stock -> Stock -> Stock
a <+> b = Map.unionWith (+) a b

(-->) :: Int -> Int -> Int
x --> y = x + y + 0x1F -- not a comment start: the operator is -->

restock :: String -> Int -> Stock -> Stock
restock name n = Map.insertWith (+) name n

total, count :: Stock -> Int
total = foldl' (+) 0 . Map.elems
count = Map.size

tagOf :: Item -> Char
tagOf item = case itemTag item of
  'x' -> '\n'
  '\'' -> '\x41'
  c | c `elem` "abc" -> c
    | otherwise -> '!'

main :: IO ()
main = do
    let stock = restock "apple" 3 Map.empty
        greeting = "tab\there, \"quoted\" \
                   \and a gap"
        ratio = 3.14e-2 + 1_000
    putStrLn greeting
    print (total stock `div` 2, ratio)
    mapM_ print $ sortOn negate [1, 2, 3 :: Int]
  where
    go' x = x * 2
