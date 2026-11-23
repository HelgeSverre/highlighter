# Survey analysis: clean the responses, fit a model, summarise by group.
library(dplyr)
library(stats)

MAX_AGE <- 120L
threshold <- 0x1FL
ratio <- 1.5e-3
growth <- .25
z <- 2 + 3i

#' Replace impossible ages with NA.
#' @param x a numeric vector
clean_age <- function(x, max_age = MAX_AGE) {
  x[x < 0 | x > max_age] <- NA
  x
}

describe <- function(df, ...) {
  if (is.null(df) || nrow(df) == 0L) {
    return(NULL)
  } else if (anyNA(df$age)) {
    warning("missing ages: ", sum(is.na(df$age)))
  }
  for (col in names(df)) {
    if (!is.numeric(df[[col]])) next
    cat(col, "mean:", mean(df[[col]], na.rm = TRUE), "\n")
  }
  invisible(df)
}

responses <- data.frame(
  id = 1:6,
  age = c(23L, 41L, -1L, 35L, 200L, NA),
  group = c("a", "b", "a", "b", "a", "b"),
  stringsAsFactors = FALSE
)

responses$age <- clean_age(responses$age)
responses$valid <<- !is.na(responses$age) & responses$group %in% c("a", "b")
99 -> total

summary_by_group <- responses |>
  filter(valid) |>
  group_by(group) |>
  summarise(n = n(), mean_age = mean(age, na.rm = TRUE))

adults <- responses %>% filter(age >= 18L) %>% nrow()
square <- \(v) v^2
pattern <- r"(\d{2}-\d{2}\s"quoted")"
label <- 'Tab:\t"done"é'
`odd name` <- stats::median(responses$age, na.rm = TRUE)

fit <- lm(age ~ group, data = responses)
slots <- fit@call
n <- 0
repeat {
  n <- n + 1
  while (n < 3 && !is.na(Inf)) n <- n + NaN
  if (n >= 3) break
}
print(c(adults, total, NA_integer_, TRUE, FALSE))
