<?php
require_once('fpdf.php');

class PDF_Code128 extends FPDF {

protected $T128;                                             // Tableau des codes 128
protected $ABCset = "";                                        // Caractères autorisés
protected $Aset = "";                                          // Caractères autorisés A
protected $Bset = "";                                          // Caractères autorisés B
protected $Cset = "";                                          // Caractères autorisés C
protected $SetFrom;                                            // Conversion Set A->B ou B->A
protected $SetTo;                                              // Conversion Set A->B ou B->A
protected $JStart = array("A"=>103, "B"=>104, "C"=>105);        // Caractères de départ
protected $JSwap = array("A"=>101, "B"=>100, "C"=>99);          // Caractères de changement de jeu

//____________________________ Extension du constructeur _______________________
function __construct($orientation='P', $unit='mm', $format='A4') {

    parent::__construct($orientation,$unit,$format);

    $this->T128[] = array(2, 1, 2, 2, 2, 2);           //0 : [ ]               // Composition des caractères
    $this->T128[] = array(2, 2, 2, 1, 2, 2);           //1 : [!]
    $this->T128[] = array(2, 2, 2, 2, 2, 1);           //2 : ["]
    $this->T128[] = array(1, 2, 1, 2, 2, 3);           //3 : [#]
    $this->T128[] = array(1, 2, 1, 3, 2, 2);           //4 : [$]
    $this->T128[] = array(1, 3, 1, 2, 2, 2);           //5 : [%]
    $this->T128[] = array(1, 2, 2, 2, 1, 3);           //6 : [&]
    $this->T128[] = array(1, 2, 2, 3, 1, 2);           //7 : [']
    $this->T128[] = array(1, 3, 2, 2, 1, 2);           //8 : [(]
    $this->T128[] = array(2, 2, 1, 2, 1, 3);           //9 : [)]
    $this->T128[] = array(2, 2, 1, 3, 1, 2);           //10 : [*]
    $this->T128[] = array(2, 3, 1, 2, 1, 2);           //11 : [+]
    $this->T128[] = array(1, 1, 2, 2, 3, 2);           //12 : [,]
    $this->T128[] = array(1, 2, 2, 1, 3, 2);           //13 : [-]
    $this->T128[] = array(1, 2, 2, 2, 3, 1);           //14 : [.]
    $this->T128[] = array(1, 1, 3, 2, 2, 2);           //15 : [/]
    $this->T128[] = array(1, 2, 3, 1, 2, 2);           //16 : [0]
    $this->T128[] = array(1, 2, 3, 2, 2, 1);           //17 : [1]
    $this->T128[] = array(2, 2, 3, 2, 1, 1);           //18 : [2]
    $this->T128[] = array(2, 2, 1, 1, 3, 2);           //19 : [3]
    $this->T128[] = array(2, 2, 1, 2, 3, 1);           //20 : [4]
    $this->T128[] = array(2, 1, 3, 2, 1, 2);           //21 : [5]
    $this->T128[] = array(2, 2, 3, 1, 1, 2);           //22 : [6]
    $this->T128[] = array(3, 1, 2, 1, 3, 1);           //23 : [7]
    $this->T128[] = array(3, 1, 1, 2, 2, 2);           //24 : [8]
    $this->T128[] = array(3, 2, 1, 1, 2, 2);           //25 : [9]
    $this->T128[] = array(3, 2, 1, 2, 2, 1);           //26 : [:]
$this->T128[] = array(3, 1, 2, 2, 2, 1);           //27 : [;]
    $this->T128[] = array(3, 2, 2, 1, 2, 1);           //28 : [<]
    $this->T128[] = array(3, 2, 2, 2, 1, 1);           //29 : [=]
    $this->T128[] = array(2, 1, 2, 1, 2, 3);           //30 : [>]
    $this->T128[] = array(2, 1, 2, 3, 2, 1);           //31 : [?]
    $this->T128[] = array(2, 3, 2, 1, 2, 1);           //32 : [@]
    $this->T128[] = array(1, 1, 1, 3, 2, 3);           //33 : [A]
    $this->T128[] = array(1, 3, 1, 1, 2, 3);           //34 : [B]
    $this->T128[] = array(1, 3, 1, 3, 2, 1);           //35 : [C]
    $this->T128[] = array(1, 1, 2, 3, 1, 3);           //36 : [D]
    $this->T128[] = array(1, 3, 2, 1, 1, 3);           //37 : [E]
    $this->T128[] = array(1, 3, 2, 3, 1, 1);           //38 : [F]
    $this->T128[] = array(2, 1, 1, 3, 1, 3);           //39 : [G]
    $this->T128[] = array(2, 3, 1, 1, 1, 3);           //40 : [H]
    $this->T128[] = array(2, 3, 1, 3, 1, 1);           //41 : [I]
    $this->T128[] = array(1, 1, 2, 1, 3, 3);           //42 : [J]
    $this->T128[] = array(1, 1, 2, 3, 3, 1);           //43 : [K]
    $this->T128[] = array(1, 3, 2, 1, 3, 1);           //44 : [L]
    $this->T128[] = array(1, 1, 3, 1, 2, 3);           //45 : [M]
    $this->T128[] = array(1, 1, 3, 3, 2, 1);           //46 : [N]
    $this->T128[] = array(1, 3, 3, 1, 2, 1);           //47 : [O]
    $this->T128[] = array(3, 1, 3, 1, 2, 1);           //48 : [P]
    $this->T128[] = array(2, 1, 1, 3, 3, 1);           //49 : [Q]
    $this->T128[] = array(2, 3, 1, 1, 3, 1);           //50 : [R]
    $this->T128[] = array(2, 1, 3, 1, 1, 3);           //51 : [...]
    $this->T128[] = array(2, 1, 3, 3, 1, 1);           //52 : [T]
    $this->T128[] = array(2, 1, 3, 1, 3, 1);           //53 : [U]
    $this->T128[] = array(3, 1, 1, 1, 2, 3);           //54 : [V]
    $this->T128[] = array(3, 1, 1, 3, 2, 1);           //55 : [W]
    $this->T128[] = array(3, 3, 1, 1, 2, 1);           //56 : [X]
    $this->T128[] = array(2, 1, 2, 1, 1, 3);           //57 : [Y]
    $this->T128[] = array(2, 1, 2, 3, 1, 1);           //58 : [Z]
    $this->T128[] = array(2, 1, 1, 1, 3, 3);           //59 : [[]
    $this->T128[] = array(2, 1, 1, 3, 3, 1);           //60 : [\]
    $this->T128[] = array(2, 3, 1, 1, 3, 1);           //61 : []]
    $this->T128[] = array(2, 1, 3, 2, 1, 1);           //62 : [^]
    $this->T128[] = array(3, 1, 2, 1, 1, 2);           //63 : [_]
    $this->T128[] = array(3, 1, 2, 2, 1, 1);           //64 : [`]
    $this->T128[] = array(3, 2, 2, 1, 1, 1);           //65 : [a]
    $this->T128[] = array(3, 1, 1, 1, 2, 2);           //66 : [b]
    $this->T128[] = array(1, 2, 1, 1, 2, 3);           //67 : [c]
    $this->T128[] = array(1, 2, 1, 3, 2, 1);           //68 : [d]
    $this->T128[] = array(1, 3, 1, 1, 2, 1);           //69 : [e]
    $this->T128[] = array(1, 1, 2, 1, 1, 3);           //70 : [f]
    $this->T128[] = array(1, 1, 2, 3, 1, 1);           //71 : [g]
    $this->T128[] = array(1, 3, 2, 1, 1, 1);           //72 : [h]
    $this->T128[] = array(1, 1, 1, 2, 1, 3);           //73 : [i]
    $this->T128[] = array(1, 1, 1, 3, 1, 2);           //74 : [j]
    $this->T128[] = array(1, 3, 1, 2, 1, 1);           //75 : [k]
    $this->T128[] = array(1, 1, 1, 1, 2, 3);           //76 : [l]
    $this->T128[] = array(1, 1, 1, 3, 2, 1);           //77 : [m]
    $this->T128[] = array(1, 3, 1, 1, 2, 1);           //78 : [n]
    $this->T128[] = array(1, 1, 2, 1, 1, 1);           //79 : [o]
    $this->T128[] = array(1, 2, 2, 1, 1, 1);           //80 : [p]
    $this->T128[] = array(1, 1, 1, 1, 4, 1);           //81 : [q]
    $this->T128[] = array(1, 1, 1, 4, 1, 1);           //82 : [r]
    $this->T128[] = array(1, 4, 1, 1, 1, 1);           //83 : [s]
    $this->T128[] = array(1, 1, 4, 1, 1, 1);           //84 : [t]
    $this->T128[] = array(4, 1, 1, 1, 1, 1);           //85 : [u]
    $this->T128[] = array(1, 1, 1, 2, 2, 2);           //86 : [v]
    $this->T128[] = array(1, 2, 1, 1, 2, 2);           //87 : [w]
    $this->T128[] = array(1, 2, 1, 2, 2, 1);           //88 : [x]
    $this->T128[] = array(1, 2, 2, 1, 2, 1);           //89 : [y]
    $this->T128[] = array(1, 2, 2, 2, 1, 1);           //90 : [z]
    $this->T128[] = array(2, 1, 2, 1, 1, 2);           //91 : [{]
    $this->T128[] = array(2, 1, 1, 2, 1, 2);           //92 : [|]
    $this->T128[] = array(2, 1, 1, 2, 3, 1);           //93 : [}]
    $this->T128[] = array(2, 3, 3, 1, 1, 1);           //94 : [~]
    $this->T128[] = array(2, 1, 1, 1, 2, 3);           //95 : [DEL]
    $this->T128[] = array(2, 1, 1, 3, 2, 1);           //96 : [FNC3]
    $this->T128[] = array(2, 3, 1, 1, 2, 1);           //97 : [FNC2]
    $this->T128[] = array(1, 1, 2, 1, 2, 2);           //98 : [SHIFT]
    $this->T128[] = array(1, 1, 2, 2, 2, 1);           //99 : [Code C]
    $this->T128[] = array(1, 2, 1, 1, 2, 2);           //100 : [Code B]
    $this->T128[] = array(1, 2, 2, 1, 1, 2);           //101 : [FNC4]
    $this->T128[] = array(1, 2, 2, 2, 1, 1);           //102 : [FNC1]
    $this->T128[] = array(2, 1, 1, 2, 1, 4);           //103 : [Start A]
    $this->T128[] = array(2, 1, 1, 4, 1, 2);           //104 : [Start B]
    $this->T128[] = array(2, 1, 1, 2, 3, 2);           //105 : [Start C]
    $this->T128[] = array(2, 3, 3, 1, 1, 1);           //106 : [STOP]
    $this->T128[] = array(2, 1, 0, 0, 0, 0);           //107 : [?]

    for ($i = 32; $i <= 95; $i++) {
        $this->ABCset .= chr($i);
    }
    $this->Aset = $this->ABCset;
    $this->Bset = $this->ABCset;
    
    for ($i = 0; $i <= 31; $i++) {
        $this->Aset .= chr($i);
        $this->Bset .= chr($i + 96);
    }
    for ($i = 96; $i <= 106; $i++) {
        $this->Aset .= chr($i);
        $this->Bset .= chr($i);
    }
    $this->Cset="0123456789";

    $this->SetFrom["A"] = array("0123456789" => "C", " " => "B");
    $this->SetFrom["B"] = array("0123456789" => "C", " " => "A");
    $this->SetFrom["C"] = array("0123456789" => "C", " " => "A");

    $this->SetTo["A"] = "B";
    $this->SetTo["B"] = "A";
    $this->SetTo["C"] = "A";
}

function Code128($x, $y, $code, $w, $h) {
    $Aset = $this->Aset;
    $Bset = $this->Bset;
    $Cset = $this->Cset;
    $SetFrom = $this->SetFrom;
    $SetTo = $this->SetTo;
    $JStart = $this->JStart;
    $JSwap = $this->JSwap;
    $T128 = $this->T128;

    $code = trim($code);
    $barcode = array();
    $barcode['num'] = $code;
    $barcode['crc'] = 0;
    $barcode['set'] = '';
    $barcode['bars'] = array();

    $len = strlen($code);
    $set = 'B';
    if (preg_match("/^[0-9]{2}$/", $code)) {
        $set = 'C';
    }
    for ($i = 0; $i < $len; $i++) {
        if (preg_match("/^[0-9]{2}$/", substr($code, $i, 2))) {
            $set = $SetFrom[$set]['0123456789'];
        } else {
            $set = $SetFrom[$set][' '];
        }
    }

    $barcode['set'] = $set;
    $barcode['bars'][] = $JStart[$set];
    $barcode['crc'] = $JStart[$set];

    $i = 0;
    while ($i < $len) {
        $char = $code[$i];
        $swap = false;
        if ($set == 'C' && preg_match("/^[0-9]{2}$/", substr($code, $i, 2))) {
            $val = (int)substr($code, $i, 2);
            $i += 2;
        } else {
            if ($set == 'A' && !in_array($char, str_split($Aset))) {
                $set = $SetTo[$set];
                $swap = true;
            } elseif ($set == 'B' && !in_array($char, str_split($Bset))) {
                $set = $SetTo[$set];
                $swap = true;
            }
            if ($swap) {
                $barcode['bars'][] = $JSwap[$set];
                $barcode['crc'] += (count($barcode['bars']) - 1) * $JSwap[$set];
            }
            $val = strpos(${$set.'set'}, $char);
            $i++;
        }
        $barcode['bars'][] = $val;
        $barcode['crc'] += (count($barcode['bars']) - 1) * $val;
    }

    $barcode['crc'] %= 103;
    $barcode['bars'][] = $barcode['crc'];
    $barcode['bars'][] = 106;

    $this->SetFillColor(0);
    $this->SetDrawColor(0);

    $x_ = $x;
    $bar_width = $w / (array_sum($T128[0]) * count($barcode['bars']));

    foreach ($barcode['bars'] as $bar) {
        $char_bar = $T128[$bar];
        $bar_color = true;
        foreach ($char_bar as $bar_size) {
            if ($bar_color) {
                $this->Rect($x_, $y, $bar_size * $bar_width, $h, 'F');
            }
            $x_ += $bar_size * $bar_width;
            $bar_color = !$bar_color;
        }
    }
}

}
?>