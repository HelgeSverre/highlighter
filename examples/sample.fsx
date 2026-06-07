// F# sample — a deliberate stress test for the lexer.
module Sample.Geometry

open System

/// A generic container. Note: 'a is a *type variable*, not an unterminated string.
type Tree<'a> =
    | Leaf of 'a
    | Node of Tree<'a> * Tree<'a>

[<Literal>]
let Pi = 3.14159

// The classic trap: 'H' is a char literal, but 'a above is a type variable.
let firstInitial = 'H'
let newline = '\n'

let rec depth (tree: Tree<'a>) : int =
    match tree with
    | Leaf _ -> 1
    | Node (left, right) -> 1 + max (depth left) (depth right)

(* A block comment
   (* that nests — this inner close does not end the outer one *)
   and keeps going until the matching delimiter. *)

let numbers = [ 1 .. 10 ]

let doubledBig =
    numbers
    |> List.map (fun n -> n * 2)
    |> List.filter (fun n -> n > 4uy)

let verbatim = @"C:\path\with\no\escapes"
let interpolated = $"Pi is about {Pi}"
let triple = """She said "hi" to F#"""

printfn "%A" doubledBig
