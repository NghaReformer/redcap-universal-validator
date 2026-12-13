"""Independent check-character maths, written from the standards, not from the module.
  python tests/rights_validate_algorithms.py <IDs per method> <file.tsv>
Writes algo<TAB>kind<TAB>value<TAB>expected(0/1), 3 lines per ID: valid, one substitution, one swap."""
import random, sys
R = random.Random(20261212)
D = '0123456789'; A36 = D + 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
L26 = A36[10:]
val = {c: i for i, c in enumerate(A36)}

# --- ISO 7064 pure: sum a_i * r^i == 1 (mod M), position 0 at the right, check included
def pure_ok(s, M, r, alpha_last, n):
    v = 0
    for i, c in enumerate(s):
        last = i == len(s) - 1
        if n == 1 and last:
            if c not in alpha_last: return False
            a = alpha_last.index(c)
        else:
            if c not in (A36 if M == 37 else D): return False
            a = val[c]
        v = (v * r + a) % M
    return v == 1 and len(s) > n
def m11_2(s): return pure_ok(s, 11, 2, D + 'X', 1)
def m37_2(s): return pure_ok(s, 37, 2, A36 + '*', 1)
def m97_10(s):   # the check is 98 - payload*100 mod 97, so 02..98; its twins 00, 01 and 99 are never issued
    return s.isdigit() and s.isascii() and len(s) > 2 and int(s) % 97 == 1 and 2 <= int(s[-2:]) <= 98
# --- ISO 7064 hybrid: S_j = P_j|M+1 + a ; P_{j+1} = (S||M)*2 ; last S == 1 (mod M)
def hyb(vals, M):
    P = M
    for j, a in enumerate(vals):
        S = P % (M + 1) + a
        if j == len(vals) - 1: return S % M == 1
        T = S % M or M
        P = T * 2
def m11_10(s): return len(s) > 1 and all(c in D for c in s) and hyb([int(c) for c in s], 10)
def m37_36(s): return len(s) > 1 and all(c in A36 for c in s) and hyb([val[c] for c in s], 36)
# --- the module's own letter variants (docs Appendix A): 36 symbols folded to 26, or the Mod 37,36 value as two base-6 letters
def letters1(s): return len(s) > 1 and s[-1] in L26 and all(c in A36 for c in s) and hyb([val[c] % 26 for c in s[:-1]] + [ord(s[-1]) - 65], 26)
def letters2(s):
    if len(s) < 3 or any(c not in 'ABCDEF' for c in s[-2:]) or any(c not in A36 for c in s): return False
    v = (ord(s[-2]) - 65) * 6 + ord(s[-1]) - 65
    return hyb([val[c] for c in s[:-2]] + [v], 36)
# --- Damm: from the quasigroup x*y over the published order-10 table, checked below for total anti-symmetry
DT = ["0317598642","7092154863","4206871359","1750983426","6123045978","3674209581","5869720134","8945362017","9438617205","2581436790"]
for c in range(10):
    for x in range(10):
        for y in range(10):
            if x != y:
                assert DT[int(DT[c][x])][y] != DT[int(DT[c][y])][x]
            assert DT[x][x] == '0'
def damm(s):
    if len(s) < 2 or any(c not in D for c in s): return False
    i = 0
    for c in s: i = int(DT[i][int(c)])
    return i == 0
# --- Verhoeff: the dihedral group of the pentagon as rotations/reflections, permutation (1 5 8 9 4 2 7 0)(3 6)
def dmul(a, b):
    ra, fa = a % 5, a // 5; rb, fb = b % 5, b // 5
    return ((ra + (rb if fa == 0 else -rb)) % 5) + 5 * ((fa + fb) % 2)
perm = {1: 5, 5: 8, 8: 9, 9: 4, 4: 2, 2: 7, 7: 0, 0: 1, 3: 6, 6: 3}
def verhoeff(s):
    if len(s) < 2 or any(c not in D for c in s): return False
    c = 0
    for i, ch in enumerate(reversed(s)):
        x = int(ch)
        for _ in range(i % 8): x = perm[x]
        c = dmul(c, x)
    return c == 0
def luhn(s):
    if len(s) < 2 or any(c not in D for c in s): return False
    t = 0
    for i, c in enumerate(reversed(s)):
        d = int(c) * (2 if i % 2 else 1); t += d // 10 + d % 10
    return t % 10 == 0
def gs1(s):
    return len(s) > 1 and all(c in D for c in s) and sum(int(c) * (3 if i % 2 else 1) for i, c in enumerate(reversed(s))) % 10 == 0
def aba(s):      # 3 7 1 from the left over the payload, the check completes the sum to a multiple of 10
    return len(s) > 1 and all(c in D for c in s) and (sum(int(c) * (3, 7, 1)[i % 3] for i, c in enumerate(s[:-1])) + int(s[-1])) % 10 == 0
def mrz(s):
    return len(s) > 1 and all(c in D for c in s) and sum(int(c) * (7, 3, 1)[i % 3] for i, c in enumerate(s[:-1])) % 10 == int(s[-1])
def isbn(s):
    if len(s) < 2 or any(c not in D for c in s[:-1]) or s[-1] not in D + 'X': return False
    return (sum(int(c) * (i + 2) for i, c in enumerate(reversed(s[:-1]))) + (10 if s[-1] == 'X' else int(s[-1]))) % 11 == 0

ALG = {  # name: (test, payload alphabet, check alphabet, n check)
 'iso7064_mod37_36': (m37_36, A36, A36, 1), 'iso7064_mod11_10': (m11_10, D, D, 1), 'iso7064_mod97_10': (m97_10, D, D, 2),
 'iso7064_mod11_2': (m11_2, D, D + 'X', 1), 'iso7064_mod37_2': (m37_2, A36, A36 + '*', 1), 'iso7064_letters1': (letters1, A36, L26, 1),
 'iso7064_letters2': (letters2, A36, 'ABCDEF', 2), 'damm': (damm, D, D, 1), 'verhoeff': (verhoeff, D, D, 1), 'luhn': (luhn, D, D, 1),
 'gs1_mod10': (gs1, D, D, 1), 'aba_mod10': (aba, D, D, 1), 'mrz_mod10': (mrz, D, D, 1), 'weighted_mod11': (isbn, D, D + 'X', 1)}
# anchors printed in the docs and the standards
assert m37_36('FC10589C') and m37_36('FC30179J') and not m37_36('FC10589D') and m97_10('794' + '44') == (int('79444') % 97 == 1)
assert damm('5724') and verhoeff('2363') and luhn('79927398713') and gs1('4006381333931') and isbn('080442957X') and aba('011000015') and mrz('7408122')
assert m11_2('079X') and m11_10('0792') and m37_2('1*') and letters1('0ABCD12345N') and letters2('0ABCD12345DC')
if __name__ == '__main__':
    N = int(sys.argv[1]); out = open(sys.argv[2], 'w', encoding='utf-8', newline='\n')
    miss = {}
    for name, (ok, P, C, n) in ALG.items():
        sub = swp = swn = 0
        for _ in range(N):
            pay = ''.join(R.choice(P) for _ in range(R.randint(1, 20)))
            good = [x + y for x in C for y in (C if n == 2 else [''])]
            hits = [c for c in good if ok(pay + c)]
            assert len(hits) == 1, (name, pay, hits)
            cc = hits[-1]
            idv = pay + cc
            out.write(f"{name}\tvalid\t{idv}\t1\n")
            i = R.randrange(len(idv)); pool = [c for c in (C if i >= len(pay) else P) if c != idv[i]]
            bad = idv[:i] + R.choice(pool) + idv[i + 1:]; b = ok(bad); sub += b
            out.write(f"{name}\tsub\t{bad}\t{int(b)}\n")
            k = R.randrange(len(idv) - 1); sw = idv[:k] + idv[k + 1] + idv[k] + idv[k + 2:]
            b = ok(sw); same = sw == idv
            if not same: swn += 1; swp += b
            out.write(f"{name}\tswap\t{sw}\t{int(b)}\n")
        miss[name] = (sub, swp, swn)
        print(f"{name}\tsingle-char errors missed {sub}/{N} ({100*sub/N:.2f}%)\tswaps missed {swp}/{swn} ({100*swp/max(1,swn):.2f}%)")
