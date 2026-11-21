//! A tiny tokenizer for arithmetic expressions.

use std::collections::HashMap;
use std::fmt;

/// One lexical token, borrowing from the source text.
#[derive(Debug, Clone, PartialEq)]
pub enum Token<'src> {
    Number(f64),
    Ident(&'src str),
    Op(char),
}

#[derive(Debug)]
pub struct LexError {
    pub offset: usize,
    pub found: char,
}

impl fmt::Display for LexError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "unexpected {:?} at byte {}", self.found, self.offset)
    }
}

pub fn tokenize<'src>(source: &'src str) -> Result<Vec<Token<'src>>, LexError> {
    let mut tokens = Vec::new();
    let mut chars = source.char_indices().peekable();

    'scan: while let Some(&(start, c)) = chars.peek() {
        match c {
            ' ' | '\t' | '\n' => {
                chars.next();
            }
            '+' | '-' | '*' | '/' | '(' | ')' => {
                tokens.push(Token::Op(c));
                chars.next();
            }
            '0'..='9' => {
                let mut end = start;
                while let Some(&(i, d)) = chars.peek() {
                    if !(d.is_ascii_digit() || d == '.') {
                        break;
                    }
                    end = i + d.len_utf8();
                    chars.next();
                }
                tokens.push(Token::Number(source[start..end].parse().unwrap_or(0.0)));
            }
            c if c.is_alphabetic() || c == '_' => {
                let end = source[start..].find(|c: char| !c.is_alphanumeric()).map_or(source.len(), |n| start + n);
                tokens.push(Token::Ident(&source[start..end]));
                while chars.peek().is_some_and(|&(i, _)| i < end) {
                    chars.next();
                }
            }
            '#' => break 'scan, /* the rest of the line is a comment */
            found => return Err(LexError { offset: start, found }),
        }
    }
    Ok(tokens)
}

fn main() {
    let constants: HashMap<&'static str, f64> = HashMap::from([("pi", 3.14159_f64), ("answer", 42u8 as f64)]);
    let source = r#"2 * pi + "answer" # trailing"#;
    match tokenize("2 * pi + answer # trailing") {
        Ok(tokens) => println!("{} tokens from {source}, {} constants", tokens.len(), constants.len()),
        Err(error) => eprintln!("error: {error}\n"),
    }
    let _mask = 0xFF_u32 | 0b1010 | 1 << 4;
}
