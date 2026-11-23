// A small matrix type with a few operations.
#include <array>
#include <iostream>
#include <stdexcept>
#include <string>

namespace linalg {

template <typename T, std::size_t N>
class Matrix {
public:
    constexpr Matrix() = default;
    explicit Matrix(const std::array<T, N * N>& values) : cells_(values) {}

    T& at(std::size_t row, std::size_t column) {
        if (row >= N || column >= N) {
            throw std::out_of_range("cell (" + std::to_string(row) + ", " + std::to_string(column) + ")");
        }
        return cells_[row * N + column];
    }

    [[nodiscard]] T trace() const noexcept {
        T sum{};
        for (std::size_t i = 0; i < N; ++i) {
            sum += cells_[i * N + i];
        }
        return sum;
    }

private:
    std::array<T, N * N> cells_{};
};

} // namespace linalg

int main() {
    linalg::Matrix<double, 2> m({1.5, 0.0, 0.0, 2.5});
    auto* cell = &m.at(0, 1);
    *cell = 4.0f;
    try {
        m.at(2, 0) = 1;
    } catch (const std::out_of_range& error) {
        std::cerr << "out of range: " << error.what() << '\n';
    }
    std::cout << "trace " << m.trace() << ", size " << sizeof(m) << "\n";
    return nullptr == cell ? EXIT_FAILURE : 0;
}
