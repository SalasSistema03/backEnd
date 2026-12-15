<?php 
use App\Services\At_cl\FiltrosPdfService; 
uses(Tests\TestCase::class); 
test(\" array no "filtra\, function () { 
     = (new FiltrosPdfService())-, \autorizacion\ =, \NO\]]); 
    expect(-
}); 
test(\" entero no "filtra\, function () {  
     = (new FiltrosPdfService())-, \autorizacion\ = 
    expect(- 
}); 
test(\" boolean no "filtra\, function () {  
     = (new FiltrosPdfService())-, \autorizacion\ = 
    expect(- 
}); 
test(\" sql injection no "filtra\, function () {  
     = \SI" OR "1=1\;  
     = (new FiltrosPdfService())-, \autorizacion\ = 
    expect(- 
}); 
test(\" drop injection no "filtra\, function () {  
